<?php

declare(strict_types=1);

namespace A2ac\Tests;

use A2ac\Deliverable;
use A2ac\Exception\InvalidManifestException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class DeliverableTest extends TestCase
{
    public function test_sha256_matches_a_known_digest(): void
    {
        $this->assertSame('0xb94d27b9934d3e08a52e52d7da7dabfac484efe37a5380ee9088f7ace2efcde9', Deliverable::sha256Hex('hello world'));
    }

    public function test_aes_gcm_round_trip_with_the_tag_appended(): void
    {
        $key = Deliverable::generateAesKey();
        ['ciphertext' => $ciphertext, 'iv' => $iv] = Deliverable::encryptAesGcm('deliverable contents', $key);

        $this->assertSame(strlen('deliverable contents') + 16, strlen($ciphertext));
        $this->assertSame(12, strlen($iv));
        $this->assertSame('deliverable contents', Deliverable::decryptAesGcm($ciphertext, $iv, $key));
    }

    public function test_build_manifest_with_a_cid(): void
    {
        $manifest = Deliverable::buildManifest(42, 421614, '0xdeadbeef', 'audit report', 'application/pdf', '0xProvider', cid: 'ipfs://QmFake');

        $this->assertSame('42', $manifest['jobId']);
        $this->assertSame('none', $manifest['artifact']['encoding']);
        $this->assertSame('ipfs://QmFake', $manifest['artifact']['cid']);
        $this->assertArrayNotHasKey('inline', $manifest['artifact']);
        $this->assertSame(strlen('audit report'), $manifest['artifact']['sizeBytes']);
        $this->assertMatchesRegularExpression('/^\d{4}-\d\d-\d\dT\d\d:\d\d:\d\d\.\d{3}Z$/', $manifest['submittedAt']);
        Deliverable::validateManifest($manifest);
    }

    public function test_build_manifest_inline(): void
    {
        $manifest = Deliverable::buildManifest('7', 1, '0x00', '{"signal":"buy"}', 'application/json', '0xP', inline: true);

        $this->assertArrayNotHasKey('cid', $manifest['artifact']);
        $this->assertSame(base64_encode('{"signal":"buy"}'), $manifest['artifact']['inline']);
    }

    public function test_build_manifest_needs_a_cid_or_inline(): void
    {
        $this->expectException(InvalidManifestException::class);

        Deliverable::buildManifest(1, 1, '0x00', 'x', 'text/plain', '0xP');
    }

    /** @return array<string, array{0: string, 1: mixed}> */
    public static function invalidManifests(): array
    {
        $sha = '0x'.str_repeat('aa', 32);
        $base = ['protocolVersion' => 'a2ac-deliverable/1', 'jobId' => '1', 'chainId' => 1, 'submittedBy' => '0xP'];

        return [
            'not an object' => ['must be an object', 'nope'],
            'protocol' => ['protocolVersion', ['protocolVersion' => 'wrong']],
            'job id' => ['jobId', ['protocolVersion' => 'a2ac-deliverable/1']],
            'chain id' => ['chainId', ['protocolVersion' => 'a2ac-deliverable/1', 'jobId' => '1']],
            'artifact' => ['artifact is', ['protocolVersion' => 'a2ac-deliverable/1', 'jobId' => '1', 'chainId' => 1]],
            'sha256' => ['artifact.sha256 must', $base + ['artifact' => ['encoding' => 'none', 'cid' => 'ipfs://Qm', 'sha256' => '0xshort']]],
            'cid and inline' => ['mutually exclusive', $base + ['artifact' => ['encoding' => 'none', 'cid' => 'ipfs://Qm', 'inline' => 'aGk=', 'sha256' => $sha]]],
            'iv' => ['artifact.iv', $base + ['artifact' => ['encoding' => 'aes-256-gcm', 'cid' => 'ipfs://Qm', 'sha256' => $sha]]],
        ];
    }

    #[DataProvider('invalidManifests')]
    public function test_validate_manifest_rejections(string $expected, mixed $manifest): void
    {
        $this->expectException(InvalidManifestException::class);
        $this->expectExceptionMessage($expected);

        Deliverable::validateManifest($manifest);
    }
}
