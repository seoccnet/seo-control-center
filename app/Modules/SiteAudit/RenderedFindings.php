<?php

declare(strict_types=1);

namespace SeoControlCenter\Modules\SiteAudit;

use SeoControlCenter\Modules\Research\ResearchResult;

/** Stored browser evidence only; lab findings never become CrUX measurements. */
final class RenderedFindings
{
    /** @return list<array{type: string, label: string, severity: string, advice: string, pages: int, examples: list<string>, effort: int}> */
    public static function issues(?ResearchResult $result): array
    {
        if ($result?->fetchedAt === null) {
            return [];
        }
        $groups = [];
        foreach ($result->items as $row) {
            $url = $row['url'] ?? null;
            if (!is_string($url)) {
                continue;
            }
            $findings = is_array($row['findings'] ?? null) ? $row['findings'] : [];
            foreach (['Missing title' => IssueType::MissingTitle, 'Missing description' => IssueType::MissingDescription, 'Missing H1' => IssueType::MissingH1] as $label => $type) {
                if (in_array($label, $findings, true)) {
                    $groups[$type->value][$url] = true;
                }
            }
            foreach (is_array($row['browser_resources'] ?? null) ? $row['browser_resources'] : [] as $resource) {
                if (is_array($resource) && in_array($resource['status'] ?? null, [404, 410], true)) {
                    $groups[IssueType::BrokenAsset->value][$url] = true;
                }
            }
        }
        $issues = [];
        foreach ($groups as $value => $urls) {
            $type = IssueType::from($value);
            $issues[] = ['type' => 'rendered_' . $value, 'label' => 'Browser: ' . $type->label(), 'severity' => $type->severity(),
                'advice' => $type === IssueType::BrokenAsset ? 'A browser-loaded resource returned 404 or 410. Repair its reference or restore the file; compare the saved resource evidence.' : $type->advice(),
                'pages' => count($urls), 'examples' => array_slice(array_keys($urls), 0, 3), 'effort' => \SeoControlCenter\Domain\Opportunities\Opportunity::EFFORT_LOW];
        }
        return $issues;
    }

    /**
     * Where the rendered DOM says something different from the HTML the free crawl
     * read (#32): a canonical, a noindex, a title, a heading or a set of links that
     * only exists once JavaScript ran. A difference is not automatically a defect --
     * many sites render their content client-side on purpose -- so every finding
     * here is a notice that names both sides, and nothing is compared when the free
     * audit did not crawl that URL.
     *
     * Word count is not compared: the stored browser evidence holds no page text,
     * only the fields the provider returns, so there is nothing to weigh.
     *
     * @param array<string, array{canonical: ?string, noindex: bool, title: ?string, h1: ?string, internal_links: ?int}> $rawPages the latest completed free audit, by URL
     * @return list<array{type: string, label: string, severity: string, advice: string, pages: int, examples: list<string>, effort: int}>
     */
    public static function diff(?ResearchResult $result, array $rawPages): array
    {
        if ($result?->fetchedAt === null || $rawPages === []) {
            return [];
        }
        $found = [];
        foreach ($result->items as $row) {
            $url = is_string($row['url'] ?? null) ? $row['url'] : null;
            $raw = $url !== null ? ($rawPages[$url] ?? null) : null;
            if ($url === null || $raw === null) {
                continue;
            }
            $findings = is_array($row['findings'] ?? null) ? $row['findings'] : [];
            $browserNoindex = in_array('Noindex', $findings, true);
            if ($browserNoindex !== $raw['noindex']) {
                $found['browser_noindex_' . ($browserNoindex ? 'added' : 'removed')][$url] = $browserNoindex
                    ? 'The HTML does not say noindex; the rendered page does.'
                    : 'The HTML says noindex; the rendered page does not.';
            }
            $canonical = is_string($row['canonical'] ?? null) ? $row['canonical'] : null;
            if ($canonical !== null && $raw['canonical'] !== null && $canonical !== $raw['canonical']) {
                $found['browser_canonical_changed'][$url] = 'HTML: ' . $raw['canonical'] . ' · rendered: ' . $canonical;
            }
            $title = is_string($row['title'] ?? null) ? trim($row['title']) : null;
            if ($title !== null && $raw['title'] !== null && mb_strtolower($title) !== mb_strtolower(trim($raw['title']))) {
                $found['browser_title_changed'][$url] = 'HTML: “' . $raw['title'] . '” · rendered: “' . $title . '”';
            }
            $h1 = is_array($row['h1s'] ?? null) ? ($row['h1s'][0] ?? null) : null;
            $h1 = is_string($h1) ? trim($h1) : null;
            if ($h1 !== null && $raw['h1'] !== null && mb_strtolower($h1) !== mb_strtolower(trim($raw['h1']))) {
                $found['browser_h1_changed'][$url] = 'HTML: “' . $raw['h1'] . '” · rendered: “' . $h1 . '”';
            }
            $links = is_array($row['links'] ?? null) ? count($row['links']) : null;
            if ($links !== null && $raw['internal_links'] !== null && abs($links - $raw['internal_links']) >= max(3, (int) ceil($raw['internal_links'] * 0.3))) {
                $found['browser_links_changed'][$url] = 'HTML: ' . $raw['internal_links'] . ' internal links · rendered: ' . $links;
            }
        }
        $labels = [
            'browser_noindex_added' => ['The rendered page adds noindex', 'JavaScript or a header the free crawl did not see sets noindex. Search engines run JavaScript, so the page may leave the index; check whether that is intended.'],
            'browser_noindex_removed' => ['The rendered page removes noindex', 'The HTML says noindex but the rendered page does not. Which one Google honours decides whether the page can rank at all.'],
            'browser_canonical_changed' => ['The rendered page changes the canonical', 'JavaScript set a different canonical than the HTML declares. Google may consolidate the page into the rendered target; keep one canonical per page.'],
            'browser_title_changed' => ['The rendered page changes the title', 'JavaScript rewrote the title. Google indexes the rendered title, so the one written in the HTML may never be shown.'],
            'browser_h1_changed' => ['The rendered page changes the H1', 'JavaScript rewrote the main heading. The heading the browser shows is the one that counts for readers and for the page’s subject.'],
            'browser_links_changed' => ['The rendered page has a different number of internal links', 'JavaScript adds or removes at least 30% of the internal links, with a floor of three. Links that only exist after rendering are crawled only if Google renders the page.'],
        ];
        $issues = [];
        foreach ($found as $key => $examples) {
            [$label, $advice] = $labels[$key];
            $issues[] = ['type' => 'rendered_' . $key, 'label' => 'Browser: ' . $label, 'severity' => 'notice', 'advice' => $advice,
                'pages' => count($examples), 'examples' => array_slice(array_values($examples), 0, 3), 'effort' => \SeoControlCenter\Domain\Opportunities\Opportunity::EFFORT_LOW];
        }
        return $issues;
    }
}
