<?php

declare(strict_types=1);

namespace A2ac;

use A2ac\Exception\InvalidManifestException;
use RuntimeException;

/**
 * A2AC Deliverable Manifest v1: the manifest.json a JobEscrow job's
 * deliverableURI points at, plus the sha256 and AES-256-GCM (ext-openssl)
 * primitives it needs. ECIES wrapping of the AES key for the job's client
 * is left to a wrapKey callback.
 */
final class Deliverable
{
    public const PROTOCOL_VERSION = 'a2ac-deliverable/1';

    /** sha256 of $data as a 0x-prefixed hex string: what JobEscrow's deliverableHash expects. */
    public static function sha256Hex(string $data): string
    {
        return '0x'.hash('sha256', $data);
    }

    /** A fresh random 256-bit AES key (raw bytes). */
    public static function generateAesKey(): string
    {
        return random_bytes(32);
    }

    /**
     * Encrypts with a fresh random 96-bit IV. The IV isn't secret: it travels in the manifest.
     *
     * @return array{ciphertext: string, iv: string} ciphertext includes the 16-byte GCM tag at the end,
     *                                               the same layout as Web Crypto and the other SDKs
     */
    public static function encryptAesGcm(string $plaintext, string $key): array
    {
        $iv = random_bytes(12);
        $tag = '';
        $ciphertext = openssl_encrypt($plaintext, 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag, '', 16);
        if ($ciphertext === false) {
            throw new RuntimeException('AES-256-GCM encryption failed.');
        }

        return ['ciphertext' => $ciphertext.$tag, 'iv' => $iv];
    }

    public static function decryptAesGcm(string $ciphertext, string $iv, string $key): string
    {
        $tag = substr($ciphertext, -16);
        $plaintext = openssl_decrypt(substr($ciphertext, 0, -16), 'aes-256-gcm', $key, OPENSSL_RAW_DATA, $iv, $tag);
        if ($plaintext === false) {
            throw new RuntimeException('AES-256-GCM decryption failed (wrong key, IV or tampered ciphertext).');
        }

        return $plaintext;
    }

    /**
     * Builds a manifest ready to serialize, pin and submit. Pass $cid when the
     * (encrypted) bytes are already pinned, or $inline = true to embed small
     * results as base64. Pins nothing itself; see
     * JobEscrowClient::submitDeliverable() for the orchestrated path.
     *
     * @param  array{scheme: string, recipient: string, ciphertext: string}|null  $encryptedKey
     * @param  array{criteriaUri?: string, validatorScript?: string, expectedFormat?: string}|null  $acceptance
     * @return array<string, mixed>
     */
    public static function buildManifest(
        int|string $jobId,
        int $chainId,
        string $taskDescriptionHash,
        string $artifactBytes,
        string $mimeType,
        string $submittedBy,
        ?string $cid = null,
        bool $inline = false,
        ?string $iv = null,
        bool $encrypted = false,
        ?array $encryptedKey = null,
        ?array $acceptance = null,
    ): array {
        if ($cid === null && ! $inline) {
            throw new InvalidManifestException('either artifact.cid or inline must be set');
        }

        $artifact = ['encoding' => $encrypted ? 'aes-256-gcm' : 'none'];
        if ($cid !== null) {
            $artifact['cid'] = $cid;
        } else {
            $artifact['inline'] = base64_encode($artifactBytes);
        }
        $artifact['sha256'] = self::sha256Hex($artifactBytes);
        $artifact['mimeType'] = $mimeType;
        $artifact['sizeBytes'] = strlen($artifactBytes);
        if ($iv !== null) {
            $artifact['iv'] = base64_encode($iv);
        }

        $manifest = [
            'protocolVersion' => self::PROTOCOL_VERSION,
            'jobId' => (string) $jobId,
            'chainId' => $chainId,
            'taskDescriptionHash' => $taskDescriptionHash,
            'artifact' => $artifact,
        ];
        if ($encryptedKey !== null) {
            $manifest['encryptedKey'] = $encryptedKey;
        }
        if ($acceptance !== null) {
            $manifest['acceptance'] = $acceptance;
        }
        $manifest['submittedBy'] = $submittedBy;
        // Same shape as JavaScript's Date.toISOString().
        $manifest['submittedAt'] = (new \DateTimeImmutable('now', new \DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.v\Z');

        return $manifest;
    }

    /**
     * Compact JSON in field order: the bytes to pin and hash.
     *
     * @param  array<string, mixed>  $manifest
     */
    public static function manifestBytes(array $manifest): string
    {
        return json_encode($manifest, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * Structural validation only: would an evaluator have enough to go on?
     *
     * @return array<string, mixed>
     */
    public static function validateManifest(mixed $manifest): array
    {
        if (! is_array($manifest)) {
            throw new InvalidManifestException('must be an object');
        }
        if (($manifest['protocolVersion'] ?? null) !== self::PROTOCOL_VERSION) {
            throw new InvalidManifestException('protocolVersion must be "'.self::PROTOCOL_VERSION.'"');
        }
        if (! is_string($manifest['jobId'] ?? null) || $manifest['jobId'] === '') {
            throw new InvalidManifestException('jobId is required');
        }
        if (! is_int($manifest['chainId'] ?? null)) {
            throw new InvalidManifestException('chainId is required');
        }
        $artifact = $manifest['artifact'] ?? null;
        if (! is_array($artifact)) {
            throw new InvalidManifestException('artifact is required');
        }
        $encoding = $artifact['encoding'] ?? null;
        if ($encoding !== 'aes-256-gcm' && $encoding !== 'none') {
            throw new InvalidManifestException('artifact.encoding must be "aes-256-gcm" or "none"');
        }
        if (empty($artifact['cid']) && empty($artifact['inline'])) {
            throw new InvalidManifestException('artifact.cid or artifact.inline is required');
        }
        if (! empty($artifact['cid']) && ! empty($artifact['inline'])) {
            throw new InvalidManifestException('artifact.cid and artifact.inline are mutually exclusive — set exactly one');
        }
        $sha256 = $artifact['sha256'] ?? null;
        if (! is_string($sha256) || $sha256 === '') {
            throw new InvalidManifestException('artifact.sha256 is required');
        }
        if (preg_match('/^0x[0-9a-f]{64}$/', $sha256) !== 1) {
            throw new InvalidManifestException('artifact.sha256 must be a 0x-prefixed 32-byte hex string');
        }
        if ($encoding === 'aes-256-gcm' && (! is_string($artifact['iv'] ?? null) || $artifact['iv'] === '')) {
            throw new InvalidManifestException('artifact.iv is required when artifact.encoding is "aes-256-gcm"');
        }
        if (! is_string($manifest['submittedBy'] ?? null) || $manifest['submittedBy'] === '') {
            throw new InvalidManifestException('submittedBy is required');
        }

        return $manifest;
    }
}
