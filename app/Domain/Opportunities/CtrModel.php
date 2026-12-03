<?php

declare(strict_types=1);

namespace SeoControlCenter\Domain\Opportunities;

use SeoControlCenter\Domain\Keywords\Keyword;
use SeoControlCenter\Domain\Rankings\Visibility;
use SeoControlCenter\Domain\SearchConsole\DimensionRow;

/**
 * Impression-weighted empirical CTR with 1,000 prior impressions per position.
 *
 * Two refinements over one pooled integer curve (#28): a fractional position
 * interpolates between its neighbours (3.4 lies between positions 3 and 4),
 * and a segment can carry its own curve — the results pages that show an AI
 * Overview, or a device once such rows are stored — so a position is compared
 * with like-for-like results pages instead of the site-wide average.
 */
final readonly class CtrModel
{
    private const int PRIOR = 1000;

    /**
     * @param array<int, array{clicks: int, impressions: int}> $bins
     * @param array<string, array<int, array{clicks: int, impressions: int}>> $segments
     */
    public function __construct(private array $bins = [], private array $segments = []) {}

    /** @param list<DimensionRow> $queries
     * @param list<string> $brandTerms
     */
    public static function train(array $queries, ?string $domain, array $brandTerms = []): self
    {
        return new self(self::curve($queries, $domain, $brandTerms));
    }

    /**
     * Adds one curve per segment. A segment with no usable rows keeps the
     * pooled curve, so a sparse sample never invents a curve of its own.
     *
     * @param array<string, list<DimensionRow>> $rows
     * @param list<string> $brandTerms
     */
    public function withSegments(array $rows, ?string $domain, array $brandTerms = []): self
    {
        $segments = [];
        foreach ($rows as $name => $segment) {
            $bins = self::curve($segment, $domain, $brandTerms);
            if ($bins !== []) {
                $segments[$name] = $bins;
            }
        }

        return new self($this->bins, $segments);
    }

    /**
     * @param list<DimensionRow> $queries
     * @param list<string> $brandTerms
     * @return array<int, array{clicks: int, impressions: int}>
     */
    private static function curve(array $queries, ?string $domain, array $brandTerms): array
    {
        $labels = explode('.', strtolower($domain ?? ''));
        array_pop($labels); // A public suffix is not a brand term.
        foreach ($labels as $domainTerm) {
            if (mb_strlen($domainTerm) >= 3 && !in_array($domainTerm, ['www', 'shop', 'store', 'blog', 'com', 'net', 'org', 'test'], true)) {
                $brandTerms[] = $domainTerm;
            }
        }
        $bins = [];
        foreach ($queries as $row) {
            $m = $row->metrics;
            $position = (int) round($m->position);
            if ($m->impressions <= 0 || $m->clicks < 0 || $m->clicks > $m->impressions || $position < 1 || $position > 20) {
                continue;
            }
            $query = Keyword::normalize($row->key);
            if ($query === '') {
                continue;
            }
            $brand = $position <= 3 && $m->impressions >= 100 && $m->ctr() >= .45;
            foreach ($brandTerms as $term) {
                $term = Keyword::normalize($term);
                if ($term !== '' && preg_match('/(?<![\p{L}\p{N}])' . preg_quote($term, '/') . '(?![\p{L}\p{N}])/u', $query) === 1) {
                    $brand = true;
                }
            }
            if ($brand) {
                continue;
            }
            $bins[$position] ??= ['clicks' => 0, 'impressions' => 0];
            $bins[$position]['clicks'] += $m->clicks;
            $bins[$position]['impressions'] += $m->impressions;
        }

        return $bins;
    }

    public function hasSamples(?string $segment = null): bool
    {
        return ($segment !== null ? ($this->segments[$segment] ?? []) : $this->bins) !== [];
    }

    /**
     * $position may be fractional: 3.4 is 40 % of the way from position 3 to 4.
     */
    public function expected(float|int|null $position, ?string $segment = null): float
    {
        $bins = $this->binsFor($segment);
        if ($position === null) {
            return self::blended($bins, 0);
        }
        $exact = max(0.0, min(100.0, (float) $position));
        $low = (int) floor($exact);
        $high = (int) ceil($exact);
        if ($low === $high) {
            return self::blended($bins, $low);
        }
        $fraction = $exact - $low;

        return self::blended($bins, $low) * (1 - $fraction) + self::blended($bins, $high) * $fraction;
    }

    public function basis(float|int|null $position, ?string $segment = null): string
    {
        $bins = $this->binsFor($segment);
        $n = $position === null ? 0 : ($bins[(int) round((float) $position)]['impressions'] ?? 0);
        $fractional = $position !== null && (float) $position !== floor((float) $position);

        return sprintf('Expected CTR %.2f%%; %s, %s non-brand impressions at position %s%s%s; blended with %d prior impressions. Aggregate devices; bounded Google query sample.', $this->expected($position, $segment) * 100, $n > 0 ? "your site's curve" : 'global fallback', number_format($n), $position === null ? '?' : rtrim(rtrim(number_format((float) $position, 1, '.', ''), '0'), '.'), $fractional ? ' interpolated between the neighbouring positions' : '', $segment !== null && isset($this->segments[$segment]) ? ' (' . $segment . ' results pages only)' : '', self::PRIOR);
    }

    /** @return array<int, array{clicks: int, impressions: int}> */
    private function binsFor(?string $segment): array
    {
        return $segment !== null && isset($this->segments[$segment]) ? $this->segments[$segment] : $this->bins;
    }

    /** @param array<int, array{clicks: int, impressions: int}> $bins */
    private static function blended(array $bins, int $position): float
    {
        $bin = $bins[$position] ?? ['clicks' => 0, 'impressions' => 0];

        return ($bin['clicks'] + self::PRIOR * Visibility::ctr($position)) / ($bin['impressions'] + self::PRIOR);
    }

    /** Two-sided 95% Wilson upper bound: require even the plausible upper CTR below half expected. */
    public static function upper(int $clicks, int $impressions): float
    {
        if ($impressions <= 0) {
            return 1.0;
        }
        $p = max(0.0, min(1.0, $clicks / $impressions));
        $z2 = 1.96 ** 2;
        return ($p + $z2 / (2 * $impressions) + 1.96 * sqrt($p * (1 - $p) / $impressions + $z2 / (4 * $impressions ** 2))) / (1 + $z2 / $impressions);
    }
}
