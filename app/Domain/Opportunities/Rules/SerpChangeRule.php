<?php

declare(strict_types=1);

namespace SeoControlCenter\Domain\Opportunities\Rules;

use SeoControlCenter\Domain\Opportunities\Opportunity;
use SeoControlCenter\Domain\Opportunities\OpportunityRule;
use SeoControlCenter\Domain\Opportunities\OpportunityType;
use SeoControlCenter\Domain\Opportunities\ProjectSignals;
use SeoControlCenter\Domain\SerpHistory\SerpChangeDetector;
use SeoControlCenter\Domain\SerpHistory\SerpEvent;
use SeoControlCenter\Domain\SerpHistory\SerpEventText;

/**
 * The results page of a tracked search changed shape, or a tracked competitor
 * moved above the site (#29). Both come from the stored events of the rank
 * checks (ADR-039), so the finding costs no provider call.
 *
 * One finding per search, not per event: a page type that shifts and a
 * competitor that enters on the same day are one reason to look. The evidence
 * says what changed and when, and no click gain is estimated — a results-page
 * change is often a test Google rolls back.
 */
final class SerpChangeRule implements OpportunityRule
{
    public const int MAX = 20;
    /** The query's monthly clicks at a top-three position, as the stake being defended. */
    public const int TARGET_POSITION = 3;
    /** Worth a review even when the search volume is unknown. */
    private const int FLOOR = 30;

    public function requires(?Opportunity $opportunity = null): array
    {
        // The stored events are the evidence, and they were filtered to the last
        // two weeks when they were read; no coverage key gates them.
        return [];
    }

    public function evaluate(ProjectSignals $signals): array
    {
        $byKeyword = [];
        foreach ($signals->serpEvents as $event) {
            if ($event->kind === SerpChangeDetector::FORMAT_SHIFT) {
                $byKeyword[$event->keyword][] = $event;
            } elseif ($event->kind === SerpChangeDetector::COMPETITOR_ENTERED && ($event->detail['above_you'] ?? false) === true) {
                $byKeyword[$event->keyword][] = $event;
            }
        }
        $found = [];
        foreach ($byKeyword as $keyword => $events) {
            $shift = null;
            $above = [];
            foreach ($events as $event) {
                if ($event->kind === SerpChangeDetector::FORMAT_SHIFT) {
                    $shift = $event;
                } else {
                    $above[] = $event;
                }
            }
            $volume = $signals->volumeOf((string) $keyword);
            $stake = $volume !== null ? $volume * Format::MONTH_FACTOR * $signals->expectedCtr(self::TARGET_POSITION) : null;
            $latest = $events[0];
            $found[] = new Opportunity(
                OpportunityType::SerpChange,
                'serp:' . $keyword,
                $shift !== null
                    ? sprintf('Google changed the page type for “%s”', $keyword)
                    : sprintf('%s moved above you for “%s”', implode(', ', array_map(static fn(SerpEvent $e): string => $e->subject, $above)), $keyword),
                $shift !== null
                    ? 'The results page for this search now favours a different page type. What used to rank may not rank the same way again, so check the page type before optimising copy. A single check can also be a test Google rolls back: look again after the next check before rebuilding the page.'
                    : 'A competitor the project tracks entered the top 10 above the site for this search. Read their page and list what it answers that your page does not; the change may be content, links or freshness. Volatility on the same day would point at Google rather than at either page.',
                [
                    ['label' => 'Keyword', 'value' => (string) $keyword],
                    ['label' => 'What changed', 'value' => implode('; ', array_map(static fn(SerpEvent $e): string => SerpEventText::summary($e), $events))],
                    ['label' => 'Checked on', 'value' => $latest->checkedOn . ' (compared with ' . $latest->previousOn . ', ' . $latest->device . ')'],
                    ['label' => 'Search volume', 'value' => $volume !== null ? Format::int($volume) . ' / month' : 'unknown'],
                    ['label' => 'Est. clicks at stake at position 3', 'value' => $stake !== null ? Format::int($stake) . ' / month, as the stake being defended' : 'unknown'],
                    ['label' => 'Estimate', 'value' => 'No click gain is estimated: the results page changed, which is not the same as the site losing clicks.'],
                ],
                $stake !== null ? Opportunity::impactFromClicks($stake) : self::FLOOR,
                0,
                Opportunity::EFFORT_MEDIUM,
            );
        }

        return array_slice($found, 0, self::MAX);
    }
}
