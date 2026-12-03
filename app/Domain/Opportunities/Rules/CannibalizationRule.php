<?php

declare(strict_types=1);

namespace SeoControlCenter\Domain\Opportunities\Rules;

use SeoControlCenter\Domain\Keywords\Keyword;
use SeoControlCenter\Domain\Opportunities\Opportunity;
use SeoControlCenter\Domain\Opportunities\OpportunityRule;
use SeoControlCenter\Domain\Opportunities\OpportunityType;
use SeoControlCenter\Domain\Opportunities\ProjectSignals;
use SeoControlCenter\Domain\Opportunities\SignalRequirements;

final class CannibalizationRule implements OpportunityRule
{
    public function requires(?Opportunity $opportunity = null): array
    {
        return SignalRequirements::for('cannibalization', $opportunity !== null ? $opportunity->subject : '');
    }

    public function evaluate(ProjectSignals $signals): array
    {
        $found = [];
        $seen = [];
        if ($signals->panel !== null) {
            $queries = [];
            foreach ($signals->panel->splits as $row) {
                $queries[Keyword::normalize($row['query'])][] = $row;
            }
            foreach ($queries as $query => $rows) {
                $total = array_sum(array_column($rows, 'impressions'));
                if ($total < 200) {
                    continue;
                }
                $split = array_values(array_filter($rows, static fn(array $row): bool => $row['impressions'] >= $total * .2 && $row['before'] !== null && $row['after'] !== null));
                if (count($split) < 2) {
                    continue;
                }
                $before = $after = $split;
                usort($before, static fn(array $a, array $b): int => [$a['before'], $a['url']] <=> [$b['before'], $b['url']]);
                usort($after, static fn(array $a, array $b): int => [$a['after'], $a['url']] <=> [$b['after'], $b['url']]);
                if ($before[0]['url'] === $after[0]['url'] || abs($before[0]['before'] - $after[0]['before']) < 1 || abs($before[0]['after'] - $after[0]['after']) < 1) {
                    continue;
                }
                usort($split, static fn(array $a, array $b): int => [$b['clicks'], $b['impressions'], $a['url']] <=> [$a['clicks'], $a['impressions'], $b['url']]);
                $found[] = new Opportunity(OpportunityType::Cannibalization, 'query:' . $query, 'Review competing URLs for “' . $query . '”', 'At least two URLs hold 20% of observed impressions each and their relative positions flip between the two halves of the 28-day window. This is evidence of overlapping visibility, not proof that multiple URLs harm rankings. Check intent before consolidating, canonicalizing or strengthening internal links.', [
                    ['label' => 'Query', 'value' => $query],
                    ['label' => 'Page', 'value' => $split[0]['url']],
                    ['label' => 'Winning URL recommendation', 'value' => $split[0]['url'] . ' (most recorded clicks, then impressions; review intent before choosing)'],
                    ['label' => 'Impression split', 'value' => implode('; ', array_map(static fn(array $row): string => sprintf('%s: %.1f%%, position %.1f → %.1f', $row['url'], 100 * $row['impressions'] / $total, $row['before'], $row['after']), $split))],
                    ['label' => 'Traffic at stake', 'value' => number_format(array_sum(array_column($rows, 'clicks'))) . ' recorded clicks; incremental gain unknown'],
                    ['label' => 'URLs touched', 'value' => (string) count($split)],
                ], Opportunity::impactFromClicks(array_sum(array_column($rows, 'clicks')) * Format::MONTH_FACTOR), 0, count($split) > 4 ? Opportunity::EFFORT_HIGH : Opportunity::EFFORT_MEDIUM, urlsTouched: count($split));
            }
        }
        // #29: the same finding, from what the target pages view already knows.
        // A query reported once keeps the position-flip evidence above.
        $seen = array_flip(array_map(static fn(Opportunity $o): string => $o->subject, $found));
        $found = [...$found, ...self::targets($signals, $seen)];

        return array_slice($found, 0, 100);
    }

    /**
     * A tracked keyword whose ranking page is not the page the team chose, or
     * whose ranking page keeps changing. Both are overlap evidence the target
     * pages view computes, and neither is proof that consolidation helps.
     *
     * @param array<string, int> $seen subjects already reported
     * @return list<Opportunity>
     */
    private static function targets(ProjectSignals $signals, array $seen): array
    {
        $found = [];
        foreach ($signals->targetPages as $row) {
            $query = Keyword::normalize($row['keyword']);
            $subject = 'query:' . $query;
            if ($query === '' || isset($seen[$subject])) {
                continue;
            }
            // "other" and the switch threshold come from the target pages view.
            $wrongPage = $row['status'] === 'other';
            if (!$wrongPage && $row['switches'] < 2) {
                continue;
            }
            $seen[$subject] = 1;
            $position = $row['position'];
            $extra = $row['volume'] !== null && $position !== null
                ? $row['volume'] * Format::MONTH_FACTOR * max(0.0, $signals->expectedCtr(3) - $signals->expectedCtr($position))
                : null;
            $found[] = new Opportunity(
                OpportunityType::Cannibalization,
                $subject,
                $wrongPage
                    ? sprintf('“%s” is ranked by %s, not by the page you chose', $row['keyword'], Format::path((string) $row['url']))
                    : sprintf('A different page ranks for “%s” every few checks', $row['keyword']),
                $wrongPage
                    ? 'The page Search Console shows for this search is not the page the team chose for it. Either the chosen page is not the one Google prefers, or several pages answer the search and the ranking one keeps changing. Decide which page should own it, then strengthen that page and link the others to it; consolidating blindly can lose the visibility the current page already has.'
                    : 'The ranking page changed at least twice in the last 90 days: several pages answer this search, and Google picks a different one depending on the check. That is overlap, not yet harm. Pick one page to own it, make the others clearly about something else, and link them to the owner.',
                [
                    ['label' => 'Keyword', 'value' => $row['keyword']],
                    ['label' => 'Ranking URL', 'value' => $row['url'] ?? '—'],
                    ['label' => 'Chosen page', 'value' => $row['target'] ?? 'no page chosen yet'],
                    ['label' => 'Page changes in 90 days', 'value' => (string) $row['switches']],
                    ['label' => 'Pages seen', 'value' => $row['pages'] === [] ? 'none recorded' : implode('; ', $row['pages'])],
                    ['label' => 'Position', 'value' => $position === null ? 'not ranking' : (string) $position . ' (check of ' . $row['checkedOn'] . ')'],
                    ['label' => 'Search volume', 'value' => $row['volume'] !== null ? Format::int($row['volume']) . ' / month' : 'unknown'],
                    ['label' => 'Est. extra clicks at position 3', 'value' => $extra !== null ? Format::int($extra) . ' / month' : 'unknown'],
                ],
                $extra !== null ? Opportunity::impactFromClicks($extra) : 20,
                0,
                Opportunity::EFFORT_MEDIUM,
                estimatedClicks: $extra,
                urlsTouched: max(1, count($row['pages'])),
            );
        }

        return $found;
    }
}
