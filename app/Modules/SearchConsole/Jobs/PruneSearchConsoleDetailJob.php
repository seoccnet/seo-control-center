<?php

declare(strict_types=1);

namespace SeoControlCenter\Modules\SearchConsole\Jobs;

use SeoControlCenter\Core\Queue\JobContext;
use SeoControlCenter\Core\Queue\JobHandler;
use SeoControlCenter\Core\Support\Clock;
use SeoControlCenter\Domain\Projects\ProjectRepository;
use SeoControlCenter\Domain\SearchConsole\SearchPerformanceStore;

/**
 * Scheduled: drops Search Console daily detail that is old enough to be covered
 * by the monthly rollups, and query/page pairs past their retention window
 * (#40). Search Console data is the biggest table by far on a real install.
 *
 * Bounded on purpose: a fixed number of projects per run, a fixed batch per
 * DELETE, and a wall-clock deadline, so the job is safe on shared hosting and
 * simply continues on the next run when the time is up. Daily totals
 * (search_console_daily) are never pruned: they are the long-term aggregate.
 */
final readonly class PruneSearchConsoleDetailJob implements JobHandler
{
    public const string TYPE = 'search_console.prune';

    /** Projects handled per run, so one run cannot outlive its lease. */
    private const int PROJECTS = 25;

    public function __construct(
        private ProjectRepository $projects,
        private SearchPerformanceStore $store,
        private Clock $clock,
        private int $dailyDetailDays,
        private int $queryPageDays,
    ) {}

    public function handle(array $payload, JobContext $context): void
    {
        $now = $this->clock->now();
        $dailyBefore = $now->modify(sprintf('-%d days', max(1, $this->dailyDetailDays)))->format('Y-m-d');
        $queryPagesBefore = $now->modify(sprintf('-%d days', max(1, $this->queryPageDays)))->format('Y-m-d');
        $deadline = time() + max(5, $context->secondsRemaining() - 10);
        $continue = static fn(): bool => time() < $deadline;

        foreach (array_slice($this->projects->allActive(), 0, self::PROJECTS) as $project) {
            if (!$continue()) {
                return;
            }
            $this->store->pruneDetail($project['id'], $dailyBefore, $queryPagesBefore, $continue);
        }
    }
}
