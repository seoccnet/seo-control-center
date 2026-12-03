<?php

declare(strict_types=1);

namespace SeoControlCenter\Domain\InternalLinks;

/**
 * Internal link strength (1.8.0): PageRank over a site's own link graph.
 * Each page passes its strength on, split over the pages it links to;
 * pages without links pass theirs to every page alike. The result is
 * turned into a percentile so it reads the same on small and large sites.
 *
 * Since #31 the edges are weighted: a link in the running text passes a page's
 * strength on in full, a related-article or product card passes two fifths and
 * a menu, footer or sidebar link a tenth, so a template linking every page to
 * every other does not make them all equally strong. A rel="nofollow" internal
 * link passes nothing at all, which is what the attribute asks of search
 * engines. An audit crawled before link classes were stored keeps the old
 * unweighted behaviour.
 */
final class LinkRank
{
    public const float DAMPING = 0.85;
    private const int ITERATIONS = 50;
    private const float TOLERANCE = 1.0e-9;
    /** Link class → share of the page's strength the link passes on. */
    public const array CLASS_WEIGHTS = [LinkClass::EDITORIAL => 1.0, LinkClass::RELATED => 0.4, LinkClass::PRODUCT => 0.4, LinkClass::OTHER => 0.5, LinkClass::TEMPLATE => 0.1];
    /** A class the audit could not record still passes strength on, but never like a link in the text. */
    public const float UNKNOWN_WEIGHT = 0.5;

    private function __construct() {}

    /**
     * The weight of one internal link. Templates are the bulk of a site's
     * links, so counting them like editorial links flattens every page to the
     * same strength.
     */
    public static function weightFor(?string $class, bool $nofollow = false): float
    {
        if ($nofollow) {
            return 0.0;
        }

        return self::CLASS_WEIGHTS[$class ?? ''] ?? self::UNKNOWN_WEIGHT;
    }

    /**
     * @param list<int> $nodes
     * @param list<array{0: int, 1: int, 2?: float}> $edges from => to (=> weight, 1.0 when omitted);
     *        edges to unknown nodes, self links and edges of weight 0 are ignored
     * @return array<int, float> node => rank (sums to 1)
     */
    public static function ranks(array $nodes, array $edges): array
    {
        $count = count($nodes);
        if ($count === 0) {
            return [];
        }
        $known = array_fill_keys($nodes, true);
        $out = [];
        $in = [];
        $weightSum = [];
        foreach ($edges as $edge) {
            $from = $edge[0];
            $to = $edge[1];
            $weight = $edge[2] ?? 1.0;
            if ($from === $to || $weight <= 0.0 || !isset($known[$from], $known[$to])) {
                continue;
            }
            // One link per pair at its best weight: a text link and a menu link to the same page count once.
            $out[$from][$to] = max($weight, $out[$from][$to] ?? 0.0);
        }
        foreach ($out as $from => $targets) {
            $weightSum[$from] = array_sum($targets);
            foreach (array_keys($targets) as $to) {
                $in[$to][] = $from;
            }
        }
        $rank = array_fill_keys($nodes, 1 / $count);
        for ($i = 0; $i < self::ITERATIONS; ++$i) {
            $dangling = 0.0;
            foreach ($nodes as $node) {
                if (!isset($weightSum[$node])) {
                    $dangling += $rank[$node];
                }
            }
            $base = (1 - self::DAMPING) / $count + self::DAMPING * $dangling / $count;
            $next = [];
            $delta = 0.0;
            foreach ($nodes as $node) {
                $sum = 0.0;
                foreach ($in[$node] ?? [] as $from) {
                    $sum += $rank[$from] * $out[$from][$node] / $weightSum[$from];
                }
                $next[$node] = $base + self::DAMPING * $sum;
                $delta += abs($next[$node] - $rank[$node]);
            }
            $rank = $next;
            if ($delta < self::TOLERANCE) {
                break;
            }
        }

        return $rank;
    }

    /**
     * Percentile of each rank: the share of pages (0–100) with a lower rank.
     * Equal ranks share the same percentile.
     *
     * @param array<int, float> $ranks
     * @return array<int, int>
     */
    public static function percentiles(array $ranks): array
    {
        $count = count($ranks);
        if ($count < 2) {
            return array_map(static fn(): int => 100, $ranks);
        }
        asort($ranks);
        $result = [];
        $below = 0;
        $previous = null;
        $position = 0;
        foreach ($ranks as $node => $rank) {
            if ($previous === null || abs($rank - $previous) > 1.0e-12) {
                $below = $position;
                $previous = $rank;
            }
            $result[$node] = (int) round($below / ($count - 1) * 100);
            ++$position;
        }

        return $result;
    }
}
