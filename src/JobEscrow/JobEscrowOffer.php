<?php

declare(strict_types=1);

namespace A2ac\JobEscrow;

final class JobEscrowOffer
{
    public const STATUS_PENDING = 0;

    public const STATUS_ACCEPTED = 1;

    public const STATUS_REJECTED = 2;

    public const STATUS_WITHDRAWN = 3;

    public function __construct(
        public readonly int|string $jobId,
        public readonly int|string $providerAgentId,
        public readonly string $provider,
        public readonly string $title,
        public readonly string $description,
        public readonly int|string $proposedBudget,
        /** One of the STATUS_* constants. */
        public readonly int $status,
        public readonly int|string $createdAt,
    ) {}
}
