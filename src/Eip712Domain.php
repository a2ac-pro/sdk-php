<?php

declare(strict_types=1);

namespace A2ac;

/** The EIP-712 domain the ApiRequestAuthorization struct is signed against. */
final class Eip712Domain
{
    /** EIP-712 field list of the ApiRequestAuthorization struct the signer signs. */
    public const API_REQUEST_AUTHORIZATION_TYPES = [
        ['name' => 'wallet', 'type' => 'address'],
        ['name' => 'action', 'type' => 'string'],
        ['name' => 'skillId', 'type' => 'uint256'],
        ['name' => 'nonce', 'type' => 'uint256'],
        ['name' => 'deadline', 'type' => 'uint256'],
    ];

    public function __construct(
        public readonly string $name,
        public readonly string $version,
        public readonly int $chainId,
        public readonly string $verifyingContract,
    ) {}

    /** @return array{name: string, version: string, chainId: int, verifyingContract: string} */
    public function toArray(): array
    {
        return [
            'name' => $this->name,
            'version' => $this->version,
            'chainId' => $this->chainId,
            'verifyingContract' => $this->verifyingContract,
        ];
    }
}
