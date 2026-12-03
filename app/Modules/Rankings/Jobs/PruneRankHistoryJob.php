<?php

declare(strict_types=1);

namespace SeoControlCenter\Modules\Rankings\Jobs;

use SeoControlCenter\Core\Queue\JobContext;
use SeoControlCenter\Core\Queue\JobHandler;
use SeoControlCenter\Core\Support\Clock;
use SeoControlCenter\Domain\Competitors\CompetitorRepository;
use SeoControlCenter\Domain\Projects\ProjectRepository;
use SeoControlCenter\Domain\Rankings\RankingRepository;

/**
 * Scheduled: trims rank history that is too old to be read (#41).
 *
 * Two different cuts, because two different things are kept:
 * - The raw SERP payload of a snapshot (top_results, 1-4 KB of JSON per keyword,
 *   device and day, plus the cached People-also-ask answers) is only read for
 *   recent history, so it is cleared while the row keeps its position, absolute
 *   position, URL and SERP features for ever.
 * - Per-keyword competitor positions are dropped once they are old, because
 *   competitor_daily keeps the visibility aggregate for ever.
 *
 * Bounded like the other maintenance jobs: a fixed number of projects per run,
 * a fixed batch per statement and a wall-clock deadline.
 */
final readonly class PruneRankHistoryJob implements JobHandler
{
    public const string TYPE = 'rankings.prune';

    private const int PROJECTS = 25;

    public function __construct(
        private ProjectRepository $projects,
        private RankingRepository $rankings,
        private CompetitorRepository $competitors,
        private Clock $clock,
        private int $serpPayloadDays,
        private int $competitorDays,
    ) {}

    public function handle(array $payload, JobContext $context): void
    {
        $now = $this->clock->now();
        $payloadBefore = $now->modify(sprintf('-%d days', max(1, $this->serpPayloadDays)))->format('Y-m-d');
        $competitorBefore = $now->modify(sprintf('-%d days', max(1, $this->competitorDays)))->format('Y-m-d');
        $deadline = time() + max(5, $context->secondsRemaining() - 10);
        $continue = static fn(): bool => time() < $deadline;

        foreach (array_slice($this->projects->allActive(), 0, self::PROJECTS) as $project) {
            if (!$continue()) {
                return;
            }
            $this->rankings->stripSerpPayloads($project['id'], $payloadBefore, $continue);
            $this->competitors->pruneRankings($project['id'], $competitorBefore, $continue);
        }
    }
}
