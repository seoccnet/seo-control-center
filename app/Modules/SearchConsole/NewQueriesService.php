<?php

declare(strict_types=1);

namespace SeoControlCenter\Modules\SearchConsole;

use SeoControlCenter\Core\Authorization\Permission;
use SeoControlCenter\Domain\Accounts\User;
use SeoControlCenter\Domain\Keywords\KeywordLocale;
use SeoControlCenter\Domain\Keywords\KeywordRepository;
use SeoControlCenter\Domain\Projects\Project;
use SeoControlCenter\Domain\Projects\ProjectService;
use SeoControlCenter\Domain\SearchConsole\Metrics;
use SeoControlCenter\Domain\SearchConsole\PerformanceDimension;
use SeoControlCenter\Domain\SearchConsole\RowFilter;
use SeoControlCenter\Domain\SearchConsole\SearchPerformanceReader;
use SeoControlCenter\Domain\Shared\DateRange;

/**
 * New queries (1.6.0): Search Console queries with impressions in the
 * latest period and none in the period before it, then checked against
 * the year before that, so a query back after a break is told apart from
 * one never seen. Early signal of new demand; stored data only.
 */
final readonly class NewQueriesService
{
    public const array PERIODS = [7, 28, 90];
    public const int LIMIT = 200;
    private const int MIN_IMPRESSIONS = 2;
    private const string LOOKBACK = '-12 months';

    public function __construct(
        private SearchPerformanceReader $reader,
        private KeywordRepository $keywords,
        private ProjectService $projects,
    ) {}

    /**
     * @return array{
     *     days: int, range: ?DateRange, previous: ?DateRange, lookback: ?DateRange, complete: bool, total: int,
     *     rows: list<array{query: string, metrics: Metrics, firstTime: bool, tracked: bool}>,
     *     canTrack: bool, locale: KeywordLocale
     * }
     */
    public function report(User $user, Project $project, int $days): array
    {
        $locale = $this->keywords->lastLocale($project->id) ?? KeywordLocale::default();
        $tracked = [];
        foreach ($this->keywords->texts($project->id) as $text) {
            $tracked[mb_strtolower($text)] = true;
        }
        $report = self::emerging($this->reader, $project->id, $tracked, $days);

        return [...$report, 'canTrack' => $this->projects->can($user, Permission::ProjectsEdit, $project), 'locale' => $locale];
    }

    /**
     * The same rows without a person to authorize, for the opportunity analysis
     * that runs in a job (#29). A query counts as new when it earns impressions
     * now and had none in the twelve months before the comparison window, so a
     * returning seasonal search is not called new.
     *
     * @param array<string, true> $tracked lower-cased tracked keywords
     * @return array{
     *     days: int, range: ?DateRange, previous: ?DateRange, lookback: ?DateRange, complete: bool, total: int,
     *     rows: list<array{query: string, metrics: Metrics, firstTime: bool, tracked: bool}>
     * }
     */
    public static function emerging(SearchPerformanceReader $reader, int $projectId, array $tracked, int $days = 28): array
    {
        $days = in_array($days, self::PERIODS, true) ? $days : 28;
        $empty = ['days' => $days, 'range' => null, 'previous' => null, 'lookback' => null, 'complete' => false, 'total' => 0, 'rows' => []];
        $span = $reader->dataSpan($projectId);
        if ($span === null) {
            return $empty;
        }
        $range = DateRange::endingOn($span['last'], $days);
        $previous = DateRange::endingOn($range->from->modify('-1 day')->format('Y-m-d'), $days);
        $lookbackEnd = $previous->from->modify('-1 day');
        $lookbackFrom = max($span['first'], $lookbackEnd->modify(self::LOOKBACK)->format('Y-m-d'));
        $lookback = $lookbackFrom <= $lookbackEnd->format('Y-m-d') ? new DateRange($lookbackFrom, $lookbackEnd->format('Y-m-d')) : null;
        $complete = $reader->coveredDays($projectId, $range) >= $days && $reader->coveredDays($projectId, $previous) >= $days;

        $found = $reader->matching($projectId, PerformanceDimension::Query, $range, new RowFilter(minImpressions: self::MIN_IMPRESSIONS, sort: 'impressions', presence: 'new'), self::LIMIT);
        $rows = [];
        foreach ($found['rows'] as $row) {
            $earlier = $lookback !== null ? $reader->queryTotals($projectId, $row->key, $lookback) : null;
            $rows[] = [
                'query' => $row->key,
                'metrics' => $row->current,
                'firstTime' => $earlier === null || $earlier->impressions === 0,
                'tracked' => isset($tracked[mb_strtolower($row->key)]),
            ];
        }

        return ['days' => $days, 'range' => $range, 'previous' => $previous, 'lookback' => $lookback, 'complete' => $complete, 'total' => $found['total'], 'rows' => $rows];
    }
}
