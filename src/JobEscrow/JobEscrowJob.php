<?php

declare(strict_types=1);

namespace A2ac\JobEscrow;

final class JobEscrowJob
{
    public const STATUS_NONE = 0;

    public const STATUS_OPEN = 1;

    public const STATUS_FUNDED = 2;

    public const STATUS_SUBMITTED = 3;

    public const STATUS_COMPLETED = 4;

    public const STATUS_REJECTED = 5;

    public const STATUS_EXPIRED = 6;

    public const STATUS_DISPUTED = 7;

    public function __construct(
        public readonly string $client,
        public readonly string $provider,
        public readonly string $evaluator,
        public readonly int|string $budget,
        public readonly int|string $expiredAt,
        public readonly int|string $createdAt,
        /** One of the STATUS_* constants. */
        public readonly int $status,
        public readonly string $deliverableHash,
        public readonly string $deliverableUri,
        public readonly string $description,
    ) {}
}
