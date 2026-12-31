<?php

declare(strict_types=1);

namespace A2ac\JobEscrow;

/**
 * One JobEscrow call, handed to your readContract/writeContract callback.
 * Argument types: uint256 is int (or a decimal string past PHP_INT_MAX),
 * address and bytes32 are 0x-hex strings, string is string.
 */
final class ContractCall
{
    /**
     * @param  list<array<string, mixed>>  $abi  JSON ABI of the functions JobEscrowClient calls
     * @param  list<int|string>  $args
     */
    public function __construct(
        public readonly string $address,
        public readonly array $abi,
        public readonly string $functionName,
        public readonly array $args,
    ) {}
}
