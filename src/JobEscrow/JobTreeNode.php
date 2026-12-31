<?php

declare(strict_types=1);

namespace A2ac\JobEscrow;

/** issue #120: one job of a coordinator's tree, read straight from JobEscrow. */
final class JobTreeNode
{
    /**
     * @param  int|string  $isolatedSubJobEscrow  sub-job escrow this job's provider locked and has not used yet
     * @param  list<JobTreeNode>  $children
     */
    public function __construct(
        public readonly int|string $jobId,
        public readonly JobEscrowJob $job,
        public readonly int|string $isolatedSubJobEscrow,
        public readonly array $children,
    ) {}
}
