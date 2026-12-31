<?php

declare(strict_types=1);

namespace A2ac\Tests;

use A2ac\Deliverable;
use A2ac\JobEscrow\ContractCall;
use A2ac\JobEscrow\JobEscrowClient;
use A2ac\JobEscrow\JobEscrowJob;
use A2ac\JobEscrow\JobEscrowOffer;
use A2ac\Pinning\InMemoryPinner;
use A2ac\Pinning\PinataPinner;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class JobEscrowClientTest extends TestCase
{
    private const ADDRESS = '0x000000000000000000000000000000000000E5c0';

    /** @var list<ContractCall> */
    private array $reads = [];

    /** @var list<ContractCall> */
    private array $writes = [];

    private function escrow(mixed $readResult = null): JobEscrowClient
    {
        return new JobEscrowClient(
            self::ADDRESS,
            function (ContractCall $call) use ($readResult): mixed {
                $this->reads[] = $call;

                return $readResult;
            },
            function (ContractCall $call): string {
                $this->writes[] = $call;

                return '0xTx';
            },
        );
    }

    public function test_get_job_decodes_a_named_struct(): void
    {
        $job = $this->escrow([
            'client' => '0xC', 'provider' => '0xP', 'evaluator' => '0xE', 'budget' => '1000000', 'expiredAt' => 99,
            'createdAt' => '0x1', 'status' => 2, 'deliverableHash' => '0x'.str_repeat('00', 32), 'deliverableURI' => '',
            'description' => 'audit',
        ])->getJob(42);

        $this->assertSame(JobEscrowJob::STATUS_FUNDED, $job->status);
        $this->assertSame([1000000, 99, 1], [$job->budget, $job->expiredAt, $job->createdAt]);
        $call = $this->reads[0];
        $this->assertSame([self::ADDRESS, 'getJob', [42]], [$call->address, $call->functionName, $call->args]);
        $this->assertContains('getJob', array_column($call->abi, 'name'));
    }

    public function test_get_offer_decodes_a_positional_tuple_in_an_outputs_list(): void
    {
        $offer = $this->escrow([[5, 0, '0xP', 'Offer', 'desc', 500, 1, 10]])->getOffer(3);

        $this->assertSame([5, 'Offer', JobEscrowOffer::STATUS_ACCEPTED], [$offer->jobId, $offer->title, $offer->status]);
    }

    public function test_large_uint256_values_stay_exact_decimal_strings(): void
    {
        $job = $this->escrow([
            '0xC', '0xP', '0xE', '0x'.str_repeat('f', 32), '123456789012345678901234567890', 1, 0, '0x00', '', '',
        ])->getJob(1);

        $this->assertSame('340282366920938463463374607431768211455', $job->budget);
        $this->assertSame('123456789012345678901234567890', $job->expiredAt);
    }

    public function test_create_open_job_defaults_the_knobs_to_zero(): void
    {
        $this->escrow()->createOpenJob('0xEval', 1000000, 9999999999, 'audit');

        $this->assertSame('createOpenJob', $this->writes[0]->functionName);
        $this->assertSame(['0xEval', 1000000, 9999999999, 'audit', 0, 0, 0], $this->writes[0]->args);
    }

    public function test_claim_deliverable(): void
    {
        $this->assertSame('0xTx', $this->escrow()->claimDeliverable(7));
        $this->assertSame(['claimDeliverable', [7]], [$this->writes[0]->functionName, $this->writes[0]->args]);
    }

    public function test_submit_deliverable_pins_and_submits(): void
    {
        $pinner = new InMemoryPinner;

        $result = $this->escrow()->submitDeliverable(
            jobId: 5, chainId: 421614, taskDescriptionHash: '0x00', artifact: 'result', mimeType: 'text/plain',
            submittedBy: '0xProvider', pinner: $pinner, acceptance: ['criteriaUri' => 'ipfs://QmCriteria'],
        );

        $this->assertSame('0xTx', $result['txHash']);
        $this->assertSame('5', $result['manifest']['jobId']);
        $this->assertCount(2, $pinner->pinned);
        $pinned = $pinner->pinned[substr($result['manifestUri'], strlen('mem://'))];
        Deliverable::validateManifest(json_decode($pinned, true));
        $this->assertStringStartsWith('{"protocolVersion":"a2ac-deliverable/1","jobId":"5","chainId":421614,', $pinned);
        $this->assertSame(['submit', [5, Deliverable::sha256Hex($pinned), $result['manifestUri']]], [$this->writes[0]->functionName, $this->writes[0]->args]);
    }

    public function test_submit_deliverable_encrypts(): void
    {
        $pinner = new InMemoryPinner;
        $wrapped = null;

        $result = $this->escrow()->submitDeliverable(
            jobId: 1, chainId: 1, taskDescriptionHash: '0x00', artifact: 'secret result', mimeType: 'text/plain',
            submittedBy: '0xProvider', pinner: $pinner, encrypt: true,
            wrapKey: function (string $key) use (&$wrapped): array {
                $wrapped = $key;

                return ['scheme' => 'ecies-secp256k1', 'recipient' => '0xClient', 'ciphertext' => '0xw'];
            },
        );

        $manifest = $result['manifest'];
        $this->assertSame('aes-256-gcm', $manifest['artifact']['encoding']);
        $this->assertSame('ecies-secp256k1', $manifest['encryptedKey']['scheme']);
        $this->assertSame('secret result', Deliverable::decryptAesGcm($pinner->pinned['mem-1'], base64_decode($manifest['artifact']['iv']), $wrapped));
    }

    public function test_submit_deliverable_encrypt_needs_wrap_key(): void
    {
        $this->expectException(InvalidArgumentException::class);

        $this->escrow()->submitDeliverable(1, 1, '0x00', 'x', 'text/plain', '0xP', new InMemoryPinner, encrypt: true);
    }

    public function test_pinata_pinner_posts_multipart(): void
    {
        $fake = new FakeTransport(['IpfsHash' => 'QmHash']);

        $result = (new PinataPinner('jwt-token', $fake))->pin('bytes', 'a.txt', 'text/plain');

        $this->assertSame(['QmHash', 'ipfs://QmHash'], [$result->cid, $result->uri]);
        $this->assertSame('Bearer jwt-token', $fake->last()->header('Authorization'));
        $this->assertStringStartsWith('multipart/form-data; boundary=', $fake->last()->header('Content-Type'));
        $this->assertStringContainsString('filename="a.txt"', (string) $fake->last()->body);
        $this->assertStringContainsString("\r\n\r\nbytes\r\n", (string) $fake->last()->body);
    }

    public function test_pinata_pinner_failure(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('401');

        (new PinataPinner('bad', new FakeTransport(['error' => 'unauthorized'], 401)))->pin('x');
    }

    // issue #120: coordinator agents.

    public function test_create_sub_job_and_lock_send_the_right_calls(): void
    {
        $client = $this->escrow();

        $client->lockSubJobEscrow(1, 60_000_000);
        $client->createSubJob(1, '0xSub', '0xMe', 25_000_000, 9, 'research');

        $this->assertSame(['lockSubJobEscrow', 'createSubJob'], array_map(fn (ContractCall $c): string => $c->functionName, $this->writes));
        $this->assertSame([1, '0xSub', '0xMe', 25_000_000, 9, 'research'], $this->writes[1]->args);
    }

    public function test_get_job_tree_walks_sub_jobs(): void
    {
        $job = ['client' => '0xC', 'provider' => '0xP', 'evaluator' => '0xE', 'budget' => 1, 'expiredAt' => 9, 'createdAt' => 1, 'status' => 2, 'deliverableHash' => '0x00', 'deliverableURI' => '', 'description' => ''];
        $client = new JobEscrowClient(self::ADDRESS, static fn (ContractCall $call): mixed => match ($call->functionName) {
            'getSubJobs' => $call->args[0] === 1 ? [2, 3] : [],
            'isolatedSubJobEscrow' => $call->args[0] === 1 ? 7 : 0,
            default => $job,
        }, static fn (): string => '0xTx');

        $tree = $client->getJobTree(1);

        $this->assertSame(7, $tree->isolatedSubJobEscrow);
        $this->assertSame([2, 3], array_map(fn ($node) => $node->jobId, $tree->children));
    }

    public function test_approve_payment_token_targets_the_token(): void
    {
        $this->escrow('0xUsdc')->approvePaymentToken(60);

        $this->assertSame('0xUsdc', $this->writes[0]->address);
        $this->assertSame([self::ADDRESS, 60], $this->writes[0]->args);
    }
}
