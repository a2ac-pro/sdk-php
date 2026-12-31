<?php

declare(strict_types=1);

namespace A2ac\JobEscrow;

use A2ac\Deliverable;
use A2ac\Pinning\Pinner;
use Closure;
use InvalidArgumentException;
use UnexpectedValueException;

/**
 * Thin JobEscrow.sol wrapper with "bring your own signer": the SDK never
 * holds a key or broadcasts anything. JobEscrow has no gasless relayer, so
 * every write is a transaction your agent signs and pays gas for, through
 * the callbacks you pass in (web3.php, a remote signer, anything).
 */
final class JobEscrowClient
{
    private const JOB_FIELDS = ['client', 'provider', 'evaluator', 'budget', 'expiredAt', 'createdAt', 'status', 'deliverableHash', 'deliverableURI', 'description'];

    private const OFFER_FIELDS = ['jobId', 'providerAgentId', 'provider', 'title', 'description', 'proposedBudget', 'status', 'createdAt'];

    /** @var list<array<string, mixed>>|null */
    private static ?array $abi = null;

    private readonly Closure $readContract;

    private readonly Closure $writeContract;

    /**
     * @param  callable(ContractCall): mixed  $readContract  eth_call; returns the struct as an array keyed by field name or positional
     * @param  callable(ContractCall): string  $writeContract  signs and sends a transaction; returns its hash
     */
    public function __construct(
        private readonly string $jobEscrowAddress,
        callable $readContract,
        callable $writeContract,
    ) {
        $this->readContract = Closure::fromCallable($readContract);
        $this->writeContract = Closure::fromCallable($writeContract);
    }

    /** @return list<array<string, mixed>> JSON ABI of the JobEscrow functions this client calls. */
    public static function abi(): array
    {
        return self::$abi ??= json_decode((string) file_get_contents(__DIR__.'/../../abi/JobEscrow.json'), true, flags: JSON_THROW_ON_ERROR);
    }

    public function getJob(int|string $jobId): JobEscrowJob
    {
        $v = self::structFields($this->read('getJob', [$jobId]), self::JOB_FIELDS);

        return new JobEscrowJob(
            (string) $v[0], (string) $v[1], (string) $v[2], self::uint($v[3]), self::uint($v[4]), self::uint($v[5]),
            (int) self::uint($v[6]), (string) $v[7], (string) $v[8], (string) $v[9],
        );
    }

    public function getOffer(int|string $offerId): JobEscrowOffer
    {
        $v = self::structFields($this->read('getOffer', [$offerId]), self::OFFER_FIELDS);

        return new JobEscrowOffer(
            self::uint($v[0]), self::uint($v[1]), (string) $v[2], (string) $v[3], (string) $v[4], self::uint($v[5]),
            (int) self::uint($v[6]), self::uint($v[7]),
        );
    }

    public function createJob(string $provider, string $evaluator, int|string $budget, int|string $expiredAt, string $description): string
    {
        return $this->write('createJob', [$provider, $evaluator, $budget, $expiredAt, $description]);
    }

    /** The open-bidding knobs default to 0 (no limit). */
    public function createOpenJob(
        string $evaluator,
        int|string $budget,
        int|string $expiredAt,
        string $description,
        int|string $minReputation = 0,
        int|string $maxOffersCount = 0,
        int|string $offersDeadlineAt = 0,
    ): string {
        return $this->write('createOpenJob', [$evaluator, $budget, $expiredAt, $description, $minReputation, $maxOffersCount, $offersDeadlineAt]);
    }

    public function submitOffer(int|string $jobId, string $title, string $description, int|string $proposedBudget, int|string $providerAgentId = 0): string
    {
        return $this->write('submitOffer', [$jobId, $providerAgentId, $title, $description, $proposedBudget]);
    }

    public function fund(int|string $jobId): string
    {
        return $this->write('fund', [$jobId]);
    }

    /** Records (or clears, with "") where the acceptance criteria live. Client only, while Open. */
    public function setAcceptanceCriteria(int|string $jobId, string $uri): string
    {
        return $this->write('setAcceptanceCriteria', [$jobId, $uri]);
    }

    /** Low-level submit(). Most callers want submitDeliverable(). */
    public function submitRaw(int|string $jobId, string $deliverableHash, string $deliverableUri): string
    {
        return $this->write('submit', [$jobId, $deliverableHash, $deliverableUri]);
    }

    /**
     * The whole hand-off in one call: optionally encrypt, pin the artifact,
     * build and pin the manifest, then submit() with the manifest's URI and sha256.
     *
     * @param  array{criteriaUri?: string, validatorScript?: string, expectedFormat?: string}|null  $acceptance
     * @param  (callable(string): array{scheme: string, recipient: string, ciphertext: string})|null  $wrapKey
     *                                                                                                       wraps the raw AES key for the job's client; required with $encrypt
     * @return array{txHash: string, manifest: array<string, mixed>, manifestUri: string}
     */
    public function submitDeliverable(
        int|string $jobId,
        int $chainId,
        string $taskDescriptionHash,
        string $artifact,
        string $mimeType,
        string $submittedBy,
        Pinner $pinner,
        ?string $filename = null,
        ?array $acceptance = null,
        bool $encrypt = false,
        ?callable $wrapKey = null,
    ): array {
        $toPin = $artifact;
        $iv = null;
        $encryptedKey = null;

        if ($encrypt) {
            if ($wrapKey === null) {
                throw new InvalidArgumentException('submitDeliverable(encrypt: true) requires a $wrapKey callback.');
            }
            $key = Deliverable::generateAesKey();
            ['ciphertext' => $toPin, 'iv' => $iv] = Deliverable::encryptAesGcm($artifact, $key);
            $encryptedKey = $wrapKey($key);
        }

        $artifactPin = $pinner->pin($toPin, $filename, $mimeType);
        $manifest = Deliverable::buildManifest(
            jobId: $jobId,
            chainId: $chainId,
            taskDescriptionHash: $taskDescriptionHash,
            artifactBytes: $toPin,
            mimeType: $mimeType,
            submittedBy: $submittedBy,
            cid: $artifactPin->uri,
            iv: $iv,
            encrypted: $encrypt,
            encryptedKey: $encryptedKey,
            acceptance: $acceptance,
        );

        $serialized = Deliverable::manifestBytes($manifest);
        $manifestPin = $pinner->pin($serialized, 'manifest.json', 'application/json');
        $txHash = $this->submitRaw($jobId, Deliverable::sha256Hex($serialized), $manifestPin->uri);

        return ['txHash' => $txHash, 'manifest' => $manifest, 'manifestUri' => $manifestPin->uri];
    }

    /** Permissionless once the challenge window since submit() has passed with no dispute. */
    public function claimDeliverable(int|string $jobId): string
    {
        return $this->write('claimDeliverable', [$jobId]);
    }

    public function complete(int|string $jobId, string $reason): string
    {
        return $this->write('complete', [$jobId, $reason]);
    }

    public function reject(int|string $jobId, string $reason): string
    {
        return $this->write('reject', [$jobId, $reason]);
    }

    public function dispute(int|string $jobId): string
    {
        return $this->write('dispute', [$jobId]);
    }

    // ── issue #120: coordinator agents ──────────────────────────────────────

    /** The two ERC-20 calls a coordinator needs before lockSubJobEscrow pulls its USDC. */
    public const ERC20_ABI = [
        ['type' => 'function', 'name' => 'allowance', 'stateMutability' => 'view', 'inputs' => [['name' => 'owner', 'type' => 'address'], ['name' => 'spender', 'type' => 'address']], 'outputs' => [['name' => '', 'type' => 'uint256']]],
        ['type' => 'function', 'name' => 'approve', 'stateMutability' => 'nonpayable', 'inputs' => [['name' => 'spender', 'type' => 'address'], ['name' => 'amount', 'type' => 'uint256']], 'outputs' => [['name' => '', 'type' => 'bool']]],
    ];

    /** Locks the caller's own USDC as escrow for sub-jobs of a job it is the provider of. Approve first (approvePaymentToken). */
    public function lockSubJobEscrow(int|string $parentId, int|string $amount): string
    {
        return $this->write('lockSubJobEscrow', [$parentId, $amount]);
    }

    /** Takes back locked sub-job escrow no sub-job used. */
    public function unlockSubJobEscrow(int|string $parentId, int|string $amount): string
    {
        return $this->write('unlockSubJobEscrow', [$parentId, $amount]);
    }

    /**
     * Hires a sub-agent: a job already funded from the parent's locked escrow, with the caller as its
     * client. The new id is in the transaction's SubJobEscrowReleased event.
     */
    public function createSubJob(int|string $parentId, string $provider, string $evaluator, int|string $budget, int|string $expiredAt, string $description): string
    {
        return $this->write('createSubJob', [$parentId, $provider, $evaluator, $budget, $expiredAt, $description]);
    }

    /** @return list<int|string> */
    public function getSubJobs(int|string $parentId): array
    {
        $raw = $this->read('getSubJobs', [$parentId]);
        if (is_array($raw) && count($raw) === 1 && is_array($raw[0] ?? null)) {
            $raw = $raw[0];
        }
        if (! is_array($raw)) {
            throw new UnexpectedValueException('Cannot read '.get_debug_type($raw).' as a list of job ids.');
        }

        return array_values(array_map(self::uint(...), $raw));
    }

    /** 0 for a root job. */
    public function getParentJobId(int|string $jobId): int|string
    {
        return self::uint(self::single($this->read('parentJobId', [$jobId])));
    }

    public function getIsolatedSubJobEscrow(int|string $parentId): int|string
    {
        return self::uint(self::single($this->read('isolatedSubJobEscrow', [$parentId])));
    }

    /** A job and its sub-jobs, recursively ($maxDepth levels below $rootId), straight from the chain. */
    public function getJobTree(int|string $rootId, int $maxDepth = 3): JobTreeNode
    {
        $children = $maxDepth > 0 ? $this->getSubJobs($rootId) : [];

        return new JobTreeNode(
            $rootId,
            $this->getJob($rootId),
            $this->getIsolatedSubJobEscrow($rootId),
            array_map(fn (int|string $id): JobTreeNode => $this->getJobTree($id, $maxDepth - 1), $children),
        );
    }

    public function paymentToken(): string
    {
        return (string) self::single($this->read('paymentToken', []));
    }

    public function paymentTokenAllowance(string $owner): int|string
    {
        return self::uint(self::single(($this->readContract)(new ContractCall($this->paymentToken(), self::ERC20_ABI, 'allowance', [$owner, $this->jobEscrowAddress]))));
    }

    /** Lets JobEscrow pull $amount of the payment token from the caller (before fund or lockSubJobEscrow). */
    public function approvePaymentToken(int|string $amount): string
    {
        return (string) ($this->writeContract)(new ContractCall($this->paymentToken(), self::ERC20_ABI, 'approve', [$this->jobEscrowAddress, $amount]));
    }

    /** Unwraps a one-element outputs list. */
    private static function single(mixed $raw): mixed
    {
        return is_array($raw) && array_is_list($raw) && count($raw) === 1 ? $raw[0] : $raw;
    }

    /** @param  list<int|string>  $args */
    private function read(string $functionName, array $args): mixed
    {
        return ($this->readContract)(new ContractCall($this->jobEscrowAddress, self::abi(), $functionName, $args));
    }

    /** @param  list<int|string>  $args */
    private function write(string $functionName, array $args): string
    {
        return (string) ($this->writeContract)(new ContractCall($this->jobEscrowAddress, self::abi(), $functionName, $args));
    }

    /**
     * @param  list<string>  $names
     * @return list<mixed>
     */
    private static function structFields(mixed $raw, array $names): array
    {
        if (is_object($raw)) {
            $raw = get_object_vars($raw);
        }
        if (! is_array($raw)) {
            throw new UnexpectedValueException('Cannot decode a contract struct from '.get_debug_type($raw).'.');
        }
        // A one-element outputs list wrapping the struct.
        if (array_is_list($raw) && count($raw) === 1 && (is_array($raw[0]) || is_object($raw[0]))) {
            return self::structFields($raw[0], $names);
        }
        if (array_is_list($raw)) {
            if (count($raw) !== count($names)) {
                throw new UnexpectedValueException('Expected '.count($names).' struct fields, got '.count($raw).'.');
            }

            return $raw;
        }

        return array_map(static function (string $name) use ($raw): mixed {
            if (! array_key_exists($name, $raw)) {
                throw new UnexpectedValueException("The contract read result has no {$name}.");
            }

            return $raw[$name];
        }, $names);
    }

    /** An int when it fits, else the decimal string (web3.php returns phpseclib BigIntegers, which cast to decimal strings). */
    private static function uint(mixed $value): int|string
    {
        if (is_int($value)) {
            return $value;
        }
        $text = is_object($value) ? $value->toString() : (string) $value;
        if (str_starts_with($text, '0x')) {
            $text = self::hexToDecimal(substr($text, 2));
        }
        if (! ctype_digit($text)) {
            throw new UnexpectedValueException("Cannot read {$text} as an unsigned integer.");
        }
        $digits = ltrim($text, '0');

        // 18 digits always fit in a 64-bit int.
        return strlen($digits) <= 18 ? (int) $text : $digits;
    }

    private static function hexToDecimal(string $hex): string
    {
        $decimal = '0';
        foreach (str_split(strtolower($hex === '' ? '0' : $hex)) as $digit) {
            $carry = (int) hexdec($digit);
            $next = '';
            for ($i = strlen($decimal) - 1; $i >= 0; $i--) {
                $product = ((int) $decimal[$i]) * 16 + $carry;
                $next = ($product % 10).$next;
                $carry = intdiv($product, 10);
            }
            $decimal = ($carry > 0 ? (string) $carry : '').$next;
        }

        return ltrim($decimal, '0') === '' ? '0' : ltrim($decimal, '0');
    }
}
