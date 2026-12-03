<?php

declare(strict_types=1);

namespace SeoControlCenter\Domain\Integrations;

/**
 * Temporary retention of raw provider responses for diagnostics and
 * reprocessing. Never the canonical data model (INSTRUCTIONS.md §10).
 */
interface ProviderResponseStore
{
    /** Rows one DELETE removes before the drain loop checks the clock again (#39). */
    public const int PURGE_BATCH = 2000;

    public function store(int $workspaceId, ?int $usageId, string $provider, string $operation, int $httpStatus, string $body, \DateTimeImmutable $expiresAt): void;

    /**
     * Runs one drain: repeated bounded batches until the batch comes back short
     * or the run's seconds are spent, so a burst of expired lookups clears in
     * one run instead of falling behind a single batch per run (#39).
     *
     * @return int rows deleted
     */
    public function purgeExpired(\DateTimeImmutable $now): int;
}
