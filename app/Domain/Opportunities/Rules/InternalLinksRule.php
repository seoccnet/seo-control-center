<?php

declare(strict_types=1);

namespace SeoControlCenter\Domain\Opportunities\Rules;

use SeoControlCenter\Domain\Opportunities\Opportunity;
use SeoControlCenter\Domain\Opportunities\OpportunityRule;
use SeoControlCenter\Domain\Opportunities\OpportunityType;
use SeoControlCenter\Domain\Opportunities\ProjectSignals;
use SeoControlCenter\Domain\Opportunities\SignalRequirements;

/**
 * Pages with search demand and no more than two recorded inbound links (#31).
 *
 * Source pages are chosen by topical fit first and traffic second: a donor in
 * the same saved topic as the target, or one that shares at least two words of
 * its address with it, comes before a high-traffic page that has nothing to do
 * with it. Raw traffic alone is not a reason to link, so a suggestion that rests
 * only on traffic says so in its evidence.
 */
final class InternalLinksRule implements OpportunityRule
{
    /** Donors the rule considers at most, before ranking them per target. */
    private const int POOL = 200;
    private const int PER_TARGET = 3;
    private const int MIN_DONOR_CLICKS = 20;
    private const int SHARED_WORDS = 2;

    public function requires(?Opportunity $opportunity = null): array
    {
        return SignalRequirements::for('internal_links', $opportunity !== null ? $opportunity->subject : '');
    }

    public function evaluate(ProjectSignals $signals): array
    {
        if ($signals->panel === null) {
            return [];
        }
        $pages = $signals->googlePages ?? $signals->pages;
        $metrics = [];
        foreach ($pages as $row) {
            $metrics[$row->key] = $row->metrics;
        }
        usort($pages, static fn($a, $b): int => [$b->metrics->clicks, $b->metrics->impressions, $a->key] <=> [$a->metrics->clicks, $a->metrics->impressions, $b->key]);
        $indexable = array_fill_keys(array_column(array_filter($signals->panel->auditPages, static fn(array $row): bool => !$row['noindex']), 'url'), true);
        $donors = array_slice(array_values(array_filter($pages, static fn($row): bool => isset($indexable[$row->key]) && $row->metrics->clicks >= self::MIN_DONOR_CLICKS)), 0, self::POOL);
        $topics = self::topics($signals);
        $found = [];
        foreach ($signals->panel->auditPages as $page) {
            $m = $metrics[$page['url']] ?? null;
            if ($page['noindex'] || $page['inbound'] > 2 || $m === null || $m->impressions < 100 || $m->position < 4) {
                continue;
            }
            $target = self::key($page['url']);
            $candidates = [];
            foreach ($donors as $donor) {
                $key = self::key($donor->key);
                if ($key === $target || in_array($page['url'], $signals->panel->outgoing[$donor->key] ?? [], true)) {
                    continue;
                }
                $sameTopic = isset($topics[$target], $topics[$key]) && $topics[$target] === $topics[$key];
                $shared = $sameTopic ? [] : self::shared($target, $key);
                $candidates[] = ['url' => $donor->key, 'clicks' => $donor->metrics->clicks, 'rank' => $sameTopic ? 2 : (count($shared) >= self::SHARED_WORDS ? 1 : 0), 'why' => $sameTopic ? 'same topic “' . $topics[$target] . '”' : (count($shared) >= self::SHARED_WORDS ? 'shares “' . implode('”, “', array_slice($shared, 0, 3)) . '” with the page' : 'traffic only')];
            }
            // Topical fit first, then traffic; the first three are the suggestion.
            usort($candidates, static fn(array $a, array $b): int => [$b['rank'], $b['clicks'], $a['url']] <=> [$a['rank'], $a['clicks'], $b['url']]);
            $sources = array_slice($candidates, 0, self::PER_TARGET);
            if ($sources === []) {
                continue;
            }
            $lines = array_map(static fn(array $c): string => $c['url'] . ' (' . $c['why'] . ')', $sources);
            $related = array_filter($sources, static fn(array $c): bool => $c['rank'] > 0);
            $found[] = new Opportunity(OpportunityType::InternalLinks, 'page:' . $page['url'], 'Add relevant internal links to ' . Format::path($page['url']), 'The latest complete audit records no more than two inbound links to a page with search demand and weak visibility. The suggested source pages do not already link to it in the recorded graph' . ($related === [] ? ', and none of them is topically related to it: pick one only if the subject really fits, or fix the page instead.' : '; the ones in the same topic or sharing words with it come first, because a link in related text is worth more than one from an unrelated popular page.') . ' A missing link is not proof of a ranking cause.', [
                ['label' => 'Page', 'value' => $page['url']],
                ['label' => 'Inbound links', 'value' => (string) $page['inbound']],
                ['label' => 'Impressions', 'value' => number_format($m->impressions)],
                ['label' => 'Average position', 'value' => Format::position($m->position)],
                ['label' => 'Suggested source pages', 'value' => implode('; ', $lines)],
                ['label' => 'How sources were chosen', 'value' => 'Same topic first, then two shared words in the address, then traffic. Menus and footers are not counted as links.'],
                ['label' => 'URLs touched', 'value' => (string) (count($sources) + 1)],
            ], Opportunity::impactFromClicks($m->impressions * Format::MONTH_FACTOR * $signals->expectedCtr(8)), 0, count($sources) > 1 ? Opportunity::EFFORT_MEDIUM : Opportunity::EFFORT_LOW, urlsTouched: count($sources) + 1);
        }

        return array_slice($found, 0, 100);
    }

    /**
     * Page key => the label of the saved topic it belongs to (as the owner or as
     * a page of it). A page in two topics keeps the first: the point is only to
     * tell a related donor from an unrelated one.
     *
     * @return array<string, string>
     */
    private static function topics(ProjectSignals $signals): array
    {
        $topics = [];
        foreach ($signals->topics as $topic) {
            $label = is_string($topic['label'] ?? null) ? $topic['label'] : '';
            if ($label === '') {
                continue;
            }
            if (is_string($topic['owner'] ?? null)) {
                $topics[self::key($topic['owner'])] ??= $label;
            }
            foreach (is_array($topic['pages'] ?? null) ? $topic['pages'] : [] as $page) {
                if (is_array($page) && is_string($page['url'] ?? null)) {
                    $topics[self::key($page['url'])] ??= $label;
                }
            }
        }

        return $topics;
    }

    /**
     * Words of two addresses that both use, ignoring short ones and numbers.
     *
     * @return list<string>
     */
    private static function shared(string $a, string $b): array
    {
        return array_values(array_intersect(self::words($a), self::words($b)));
    }

    /** @return list<string> */
    private static function words(string $key): array
    {
        // The keys are host + path: only the path says what a page is about, or
        // every page of one site would share the host's words.
        $slash = strpos($key, '/');
        $path = $slash === false ? '' : substr($key, $slash);
        $words = [];
        foreach (preg_split('/[^a-z0-9]+/', strtolower($path), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
            if (mb_strlen($word) >= 3 && !ctype_digit($word)) {
                $words[$word] = true;
            }
        }

        return array_map('strval', array_keys($words));
    }

    /** One page regardless of scheme, host case, "www." or a trailing slash. */
    private static function key(string $url): string
    {
        $parts = parse_url(trim($url));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $host = str_starts_with($host, 'www.') ? substr($host, 4) : $host;

        return $host . rtrim((string) ($parts['path'] ?? ''), '/');
    }
}
