<?php

declare(strict_types=1);

namespace SeoControlCenter\Domain\Opportunities\Rules;

use SeoControlCenter\Domain\Opportunities\Opportunity;
use SeoControlCenter\Domain\Opportunities\OpportunityRule;
use SeoControlCenter\Domain\Opportunities\OpportunityType;
use SeoControlCenter\Domain\Opportunities\ProjectSignals;

/**
 * A search that did not exist a year ago and already earns impressions (#29).
 *
 * A brand-new search is usually still served by pages that only partly answer
 * it, so early presence is worth more than the same position won later, when
 * the results page has settled. The rule is deliberately narrow: it needs the
 * query to be absent from the twelve months before the comparison window (so a
 * returning seasonal search is not called new), untracked, and below the top
 * five, where there is still somewhere to move to. Brand searches are left to
 * BrandSearchRule: they are about protecting the name, not owning a new topic.
 */
final class EmergingQueryRule implements OpportunityRule
{
    public const int MIN_IMPRESSIONS = 20;
    public const int MIN_POSITION = 6;
    public const int TARGET_POSITION = 3;
    public const int LIMIT = 30;

    public function requires(?Opportunity $opportunity = null): array
    {
        return ['search_console'];
    }

    public function evaluate(ProjectSignals $signals): array
    {
        $brands = $signals->brandTerms();
        $found = [];
        foreach ($signals->emergingQueries as $row) {
            $m = $row['metrics'];
            $position = (int) round($m->position);
            if (!$row['firstTime'] || $row['tracked'] || $m->impressions < self::MIN_IMPRESSIONS || $position <= self::MIN_POSITION) {
                continue;
            }
            if ($brands !== [] && BrandSearchRule::isBrand($row['query'], $brands)) {
                continue;
            }
            $extra = $m->impressions * Format::MONTH_FACTOR * max(0.0, $signals->expectedCtr(self::TARGET_POSITION) - $signals->expectedCtr($m->position));
            $found[] = new Opportunity(
                OpportunityType::EmergingQuery,
                'query:' . $row['query'],
                sprintf('“%s” is a new search; you already rank %s', $row['query'], Format::position($m->position)),
                'This search had no impressions a year ago and now earns them. New searches are usually served by pages that only partly answer them, so a page that answers it properly can take the position before the results settle. Check the current top results first: if they already answer it well, the impression is the whole opportunity.',
                [
                    ['label' => 'Query', 'value' => $row['query']],
                    ['label' => 'First seen', 'value' => 'no impressions in the twelve months before ' . ($signals->searchConsoleWindow !== '' ? $signals->searchConsoleWindow : 'this window') . '; every impression it has was earned in this window'],
                    ['label' => 'Average position', 'value' => Format::position($m->position)],
                    ['label' => 'Impressions', 'value' => Format::int($m->impressions)],
                    ['label' => 'Clicks', 'value' => Format::int($m->clicks)],
                    ['label' => 'CTR model', 'value' => $signals->ctrBasis(self::TARGET_POSITION)],
                    ['label' => 'Est. extra clicks at position 3', 'value' => Format::int($extra) . ' / month, if the search keeps its demand'],
                ],
                Opportunity::impactFromClicks($extra),
                0,
                Opportunity::EFFORT_MEDIUM,
                estimatedClicks: $extra,
            );
        }
        usort($found, static fn(Opportunity $a, Opportunity $b): int => $b->impact <=> $a->impact);

        return array_slice($found, 0, self::LIMIT);
    }
}
