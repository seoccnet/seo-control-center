<?php

declare(strict_types=1);

namespace SeoControlCenter\Domain\Opportunities;

/**
 * Orders findings from local evidence only. Action plans (PlaybookLibrary,
 * ADR-031) are guidance and never enter ordering.
 */
final class OpportunityPrioritizer
{
    public static function blocked(StoredOpportunity $row): bool
    {
        return array_any($row->evidence, static fn(array $item): bool => $item['label'] === 'Prerequisites');
    }

    public static function compare(StoredOpportunity $a, StoredOpportunity $b): int
    {
        return [self::blocked($a), -$a->priority, $a->publicId] <=> [self::blocked($b), -$b->priority, $b->publicId];
    }

    /** @param list<StoredOpportunity> $rows
     * @param array<string, array{measured: int, win_rate: float}> $playbookWinRates optional ResultsLedger win-rates keyed by OpportunityType value
     * @return list<StoredOpportunity> no type can consume more than three of ten places
     */
    public function weekly(array $rows, array $playbookWinRates = []): array
    {
        usort($rows, static fn(StoredOpportunity $a, StoredOpportunity $b): int => [self::blocked($a), -self::weightedPriority($a, $playbookWinRates), $a->publicId] <=> [self::blocked($b), -self::weightedPriority($b, $playbookWinRates), $b->publicId]);
        $counts = [];
        $result = [];
        foreach ($rows as $row) {
            if (($counts[$row->type->value] ?? 0) >= 3) {
                continue;
            }
            $counts[$row->type->value] = ($counts[$row->type->value] ?? 0) + 1;
            $result[] = $row;
            if (count($result) === 10) {
                break;
            }
        }
        return $result;
    }

    /**
     * Weights an opportunity's priority by its site-specific ResultsLedger playbook win-rate
     * once at least 3 measured outcomes exist (factor 0.75x at 0% win-rate to 1.25x at 100%).
     *
     * @param array<string, array{measured: int, win_rate: float}> $playbookWinRates
     */
    public static function weightedPriority(StoredOpportunity $row, array $playbookWinRates): float
    {
        $stat = $playbookWinRates[$row->type->value] ?? null;
        if ($stat === null || $stat['measured'] < 3) {
            return $row->priority;
        }
        $rate = max(0.0, min(1.0, $stat['win_rate']));

        return round($row->priority * (0.75 + 0.5 * $rate), 4);
    }

    public static function explanation(StoredOpportunity $row, ?StoredOpportunity $next): string
    {
        $formula = sprintf('%d impact × %d confidence / 100 / %.1f effort = %.2f priority.', $row->impact, $row->confidence, Opportunity::effortDivisor($row->effort), $row->priority);
        if ($next === null) {
            return $formula . ' Unblocked work precedes work with prerequisites; equal priority uses the stable UUID. Weekly selection allows up to three findings per primary type.';
        }
        return $formula . (self::blocked($row) !== self::blocked($next) ? ' Unblocked work precedes work with prerequisites.' : sprintf(' The next action has %.2f priority; equal scores use the stable UUID.', $next->priority));
    }
}
