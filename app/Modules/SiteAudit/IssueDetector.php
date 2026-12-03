<?php

declare(strict_types=1);

namespace SeoControlCenter\Modules\SiteAudit;

use SeoControlCenter\Domain\InternalLinks\AnchorQuality;
use SeoControlCenter\Modules\SiteAudit\Crawler\Hreflang;
use SeoControlCenter\Modules\SiteAudit\Crawler\Pagination;
use SeoControlCenter\Modules\SiteAudit\Crawler\StructuredDataCheck;

/**
 * Turns the crawled pages of an audit into issues and a health score.
 * Content checks (title, description, headings, text) apply to indexable
 * HTML pages only: pages with noindex or a canonical elsewhere are not
 * meant to rank.
 */
final class IssueDetector
{
    public const int SLOW_MS = 2000;
    public const int TITLE_MAX = 60;
    public const int TITLE_MIN = 10;
    public const int DESCRIPTION_MAX = 160;
    public const int THIN_WORDS = 200;
    /** Weakly anchored links in the text before the page is worth reporting (#31). */
    public const int WEAK_ANCHORS = 3;
    /** Articles shorter than this rarely state facts that need a source (0.42.0). */
    public const int SOURCE_WORDS = 600;
    /** Pages more than this many clicks from the start page are reported as deep. */
    public const int MAX_DEPTH = 3;
    /** Paths of pages that state who runs the site (0.50.0). */
    public const string CONTACT_PATH = '#(^|/)(contact|contact-us|kontakt|contacto|contatti|impressum|imprint|about|about-us|o-nama|uber-uns|ueber-uns)(/|\.html?$|$)#i';
    /** Organization types that describe who runs a site (LocalBusiness types count too). */
    public const array ORGANIZATION_TYPES = ['Organization', 'Corporation', 'OnlineStore', 'OnlineBusiness', 'NGO', 'NewsMediaOrganization', 'EducationalOrganization'];

    /**
     * @param list<AuditPage> $pages
     * @param array<int, int> $inbound page id => number of pages linking to it
     * @param bool $complete the crawl found every page it could (no page limit hit); only then is an unlinked page certainly not linked
     * @param list<array{pageId: int, type: IssueType, detail: ?string}> $resourceIssues
     * @param int $sitemapLimit how many sitemap URLs the audit could take; with fewer listed, the sitemap was read in full (1.5.0); 0 = unknown
     * @param array<int, list<string>> $nofollowLinks internal targets each page marked rel="nofollow" (#31)
     * @param array<int, list<array{anchor: ?string, url: string}>> $anchors links in each page's running text (#31)
     * @param list<array{host: string, pages: int}> $templateHosts hosts linked followed from a template region on many pages (#31)
     * @return array{issues: list<array{pageId: int, type: IssueType, detail: ?string}>, score: ?int, counts: array{error: int, warning: int, notice: int}}
     */
    public static function detect(array $pages, array $inbound, bool $complete = true, array $resourceIssues = [], int $sitemapLimit = 0, array $nofollowLinks = [], array $anchors = [], array $templateHosts = []): array
    {
        $byUrl = [];
        foreach ($pages as $page) {
            $byUrl[$page->url] = $page;
        }
        $issues = $resourceIssues;
        $add = static function (AuditPage $page, IssueType $type, ?string $detail = null) use (&$issues): void {
            $issues[] = ['pageId' => $page->id, 'type' => $type, 'detail' => $detail !== null ? mb_substr($detail, 0, 500) : null];
        };
        $linkedFrom = static function (AuditPage $page) use ($inbound): string {
            $count = $inbound[$page->id] ?? 0;

            return $count > 0 ? sprintf(' · linked from %d page%s', $count, $count === 1 ? '' : 's') : '';
        };
        // Canonical targets the audit crawled, so a chain can be followed (#31).
        $byCanonical = [];
        foreach ($pages as $page) {
            $byCanonical[self::urlKey($page->url)] = $page;
        }
        // #31: an internal rel="nofollow" withholds strength the target page was meant to get.
        if ($nofollowLinks !== []) {
            $byId = [];
            foreach ($pages as $page) {
                $byId[$page->id] = $page;
            }
            foreach ($nofollowLinks as $pageId => $targets) {
                if (isset($byId[$pageId]) && $targets !== []) {
                    $add($byId[$pageId], IssueType::InternalNofollow, self::listed(array_slice($targets, 0, 5)));
                }
            }
        }
        // #31: equity leaving the site through a followed template link. It is a
        // site-wide finding, reported once on the first crawled page.
        if ($templateHosts !== [] && $pages !== []) {
            $add($pages[0], IssueType::ExternalEquityLeak, self::listed(array_map(static fn(array $h): string => $h['host'] . ' on ' . $h['pages'] . ' pages', $templateHosts)));
        }
        if ($anchors !== []) {
            $byId ??= [];
            foreach ($pages as $page) {
                $byId[$page->id] = $page;
            }
            foreach ($anchors as $pageId => $links) {
                $weak = AnchorQuality::summarize($links);
                $count = array_sum(array_column($weak, 'count'));
                if (isset($byId[$pageId]) && $count >= self::WEAK_ANCHORS) {
                    $add($byId[$pageId], IssueType::WeakAnchor, sprintf('%d links: %s', $count, self::listed(array_map(static fn(array $g): string => '“' . $g['anchor'] . '” × ' . $g['count'], array_slice($weak, 0, 3)))));
                }
            }
        }

        $titles = [];
        $descriptions = [];
        foreach ($pages as $page) {
            if ($page->state === 'blocked') {
                $add($page, IssueType::BlockedByRobots, ltrim($linkedFrom($page), ' ·'));
                continue;
            }
            if ($page->state === 'skipped') {
                if (str_starts_with($page->url, 'http://')) {
                    $add($page, IssueType::HttpUrl, ltrim($linkedFrom($page), ' ·'));
                }
                continue;
            }
            if ($page->state !== 'done') {
                continue;
            }
            if ($complete && !$page->isLinked() && ($inbound[$page->id] ?? 0) === 0) {
                $add($page, IssueType::NotLinked);
            }
            if ($page->statusCode === null || $page->statusCode === 0) {
                $add($page, IssueType::Unreachable, ($page->error ?? 'No answer.') . $linkedFrom($page));
                continue;
            }
            if ($page->statusCode >= 500) {
                $add($page, IssueType::ServerError, 'HTTP ' . $page->statusCode . $linkedFrom($page));
                continue;
            }
            if ($page->statusCode >= 400) {
                $add($page, in_array($page->statusCode, [401, 403, 429], true) ? IssueType::FetchRefused : IssueType::BrokenPage, 'HTTP ' . $page->statusCode . $linkedFrom($page));
                continue;
            }
            if ($page->isRedirect()) {
                $target = $page->redirectTo !== null ? ($byUrl[$page->redirectTo] ?? null) : null;
                if ($target !== null && $target->isRedirect()) {
                    $add($page, IssueType::RedirectChain, sprintf('%s → %s → %s', $page->statusCode, self::relative($target->url, $page->url), $target->redirectTo !== null ? self::relative($target->redirectTo, $page->url) : '?'));
                } else {
                    $add($page, IssueType::Redirect, sprintf('%d → %s', $page->statusCode, $page->redirectTo !== null ? self::relative($page->redirectTo, $page->url) : 'no Location header'));
                }
                continue;
            }
            if ($page->durationMs !== null && $page->durationMs > self::SLOW_MS) {
                $add($page, IssueType::SlowPage, sprintf('%.1f s', $page->durationMs / 1000));
            }
            if ($page->truncated) {
                $add($page, IssueType::LargePage);
            }
            if (!$page->isHtml()) {
                continue;
            }
            // Images in the HTML (1.5.0); null means read before 1.5.0.
            if (($page->imageSignals['missing_dimensions'] ?? 0) > 0) {
                $add($page, IssueType::ImageMissingDimensions, sprintf('%d of %d images have no width and height', $page->imageSignals['missing_dimensions'] ?? 0, $page->imageSignals['images'] ?? 0));
            }
            if (($page->imageSignals['lazy_first'] ?? false) === true) {
                $add($page, IssueType::LazyMainImage, 'The first image in the content has loading="lazy"');
            }
            if ($page->noindex) {
                $add($page, IssueType::Noindex);
                continue;
            }
            if ($page->canonical !== null && $page->canonical !== $page->url) {
                $add($page, IssueType::CanonicalElsewhere, $page->canonical);
                // #31: a canonical is only useful if it lands on an indexable page
                // that does not point somewhere else again.
                foreach (self::canonicalProblems($page, $byCanonical) as [$type, $detail]) {
                    $add($page, $type, $detail);
                }
                continue;
            }
            if ($page->title === null) {
                $add($page, IssueType::MissingTitle);
            } else {
                $length = mb_strlen($page->title);
                if ($length > self::TITLE_MAX) {
                    $add($page, IssueType::TitleTooLong, sprintf('%d characters', $length));
                } elseif ($length < self::TITLE_MIN) {
                    $add($page, IssueType::TitleTooShort, sprintf('%d characters', $length));
                }
                $titles[mb_strtolower($page->title)][Pagination::series($page->url)][] = $page;
            }
            if ($page->description === null) {
                $add($page, IssueType::MissingDescription);
            } else {
                $length = mb_strlen($page->description);
                if ($length > self::DESCRIPTION_MAX) {
                    $add($page, IssueType::DescriptionTooLong, sprintf('%d characters', $length));
                }
                $descriptions[mb_strtolower($page->description)][Pagination::series($page->url)][] = $page;
            }
            if ((int) $page->h1Count === 0) {
                $add($page, IssueType::MissingH1);
            } elseif ($page->h1Count > 1) {
                $add($page, IssueType::MultipleH1, sprintf('%d H1 headings', $page->h1Count));
            }
            if ($page->wordCount !== null && $page->wordCount < self::THIN_WORDS) {
                $add($page, IssueType::ThinContent, sprintf('%d words', $page->wordCount));
            }
            // Later pages of a paginated listing are deep and carry no page-level markup by design.
            $laterPage = (Pagination::pageNumber($page->url) ?? 1) > 1;
            if (!$laterPage && $page->depth > self::MAX_DEPTH && $page->depth !== AuditPage::UNLINKED) {
                $add($page, IssueType::DeepPage, sprintf('%d clicks from the start page', $page->depth));
            }
            // Null signals mean the page was crawled before they were recorded: unknown, not missing.
            if (!$laterPage && $page->schemaTypes === []) {
                $add($page, IssueType::MissingStructuredData, match ($page->ogType) {
                    'product', 'og:product' => 'Marked as a product (og:type); add Product markup with price and availability',
                    'article' => 'Marked as an article (og:type); add Article markup with author and dates',
                    default => null,
                });
            }
            if ($page->hasAuthor === false && $page->isArticle()) {
                $add($page, IssueType::MissingAuthor);
            }
            // Null means crawled before source links were counted: unknown, not missing.
            if (!$laterPage && $page->sourceLinks === 0 && $page->isArticle() && ($page->wordCount ?? 0) >= self::SOURCE_WORDS) {
                $add($page, IssueType::MissingSources, sprintf('%d words, no link to another site in the text', $page->wordCount));
            }
            // Structured data that describes the site but not the page's own content (0.44.0).
            $missingType = $laterPage || $page->schemaTypes === null || $page->schemaTypes === [] ? null : self::missingContentType($page);
            if ($missingType !== null) {
                $add($page, IssueType::MissingContentMarkup, $missingType);
            }
            // Null citation signals mean the page was crawled before 0.43.0: unknown, not missing.
            // JSON-LD validation (1.2.0); null means crawled before it was checked.
            foreach ([
                StructuredDataCheck::INVALID => IssueType::InvalidStructuredData,
                StructuredDataCheck::INCOMPLETE => IssueType::IncompleteStructuredData,
                StructuredDataCheck::MISMATCH => IssueType::StructuredDataMismatch,
            ] as $level => $type) {
                $found = array_values(array_filter($page->schemaProblems ?? [], static fn(array $p): bool => $p['level'] === $level));
                if ($found !== []) {
                    $add($page, $type, self::listed(array_map(static fn(array $p): string => $p['type'] . ': ' . $p['problem'], $found)));
                }
            }
            if (!$laterPage && $page->citation !== null && ($page->isProduct() || $page->isCategory())) {
                $kind = $page->isProduct() ? 'Product page' : 'Category page';
                if ($page->citation['questions'] === 0 && array_intersect($page->schemaTypes ?? [], AuditPage::QUESTION_TYPES) === []) {
                    $add($page, IssueType::MissingQuestions, $kind . ': no heading phrased as a question and no FAQ markup');
                }
                if ($page->isProduct() && $page->citation['tables'] === 0) {
                    $add($page, IssueType::MissingSpecTable, 'No table or list of terms (such as size, material or flowering time)');
                }
            }
        }
        foreach (self::hreflang($pages, $byUrl) as [$page, $type, $detail]) {
            $add($page, $type, $detail);
        }
        foreach (self::sitemap($pages, $inbound, $sitemapLimit) as [$page, $type, $detail]) {
            $add($page, $type, $detail);
        }
        $business = self::missingBusinessDetails($pages);
        if ($business !== null) {
            $add($business[0], IssueType::MissingBusinessDetails, $business[1]);
        }
        foreach ([[$titles, IssueType::DuplicateTitle], [$descriptions, IssueType::DuplicateDescription]] as [$groups, $type]) {
            // The pages of one paginated series count as one page, reported on its first page.
            foreach ($groups as $series) {
                if (count($series) < 2) {
                    continue;
                }
                $first = [];
                foreach ($series as $key => $members) {
                    usort($members, static fn(AuditPage $a, AuditPage $b): int => (Pagination::pageNumber($a->url) ?? 0) <=> (Pagination::pageNumber($b->url) ?? 0));
                    $first[$key] = $members[0];
                }
                foreach ($first as $key => $page) {
                    $others = array_values(array_map(static fn(AuditPage $p): string => self::relative($p->url, $page->url), array_diff_key($first, [$key => true])));
                    sort($others);
                    $more = count($others) - 2;
                    $add($page, $type, sprintf(
                        'Same %s as %s%s',
                        $type === IssueType::DuplicateTitle ? 'title' : 'description',
                        implode(', ', array_slice($others, 0, 2)),
                        $more > 0 ? sprintf(' and %d more', $more) : '',
                    ));
                }
            }
        }

        return ['issues' => $issues, ...self::score($pages, $issues)];
    }

    /**
     * Hreflang checks (1.2.0) on every fetched HTML page with alternates:
     * codes Google cannot read, one code for two addresses, no line for the
     * page itself, no x-default in a set of several languages, an html lang
     * that disagrees with the page's own code, and, for alternates this
     * audit fetched, targets that cannot rank or do not link back. Targets
     * the audit did not fetch (other hosts, beyond the page limit) are
     * unknown and not reported. At most one issue of each type per page.
     *
     * @param list<AuditPage> $pages
     * @param array<string, AuditPage> $byUrl
     * @return list<array{AuditPage, IssueType, string}>
     */
    private static function hreflang(array $pages, array $byUrl): array
    {
        $issues = [];
        foreach ($pages as $page) {
            if ($page->state !== 'done' || !$page->isHtml() || $page->hreflang === null || $page->hreflang === []) {
                continue;
            }
            $invalid = [];
            $codes = [];
            $self = null;
            foreach ($page->hreflang as $entry) {
                $problem = Hreflang::problem($entry['lang']);
                if ($problem !== null) {
                    $invalid[] = $problem;
                    continue;
                }
                $codes[$entry['lang']][$entry['url']] = true;
                if ($entry['url'] === $page->url) {
                    $self ??= $entry['lang'];
                }
            }
            if ($invalid !== []) {
                $issues[] = [$page, IssueType::HreflangInvalidCode, self::listed(array_values(array_unique($invalid)))];
            }
            $conflicts = [];
            foreach ($codes as $code => $urls) {
                if (count($urls) > 1) {
                    $conflicts[] = sprintf('%s → %s', $code, implode(' and ', array_map(static fn(string $u): string => self::relative($u, $page->url), array_slice(array_keys($urls), 0, 2))));
                }
            }
            if ($conflicts !== []) {
                $issues[] = [$page, IssueType::HreflangConflict, self::listed($conflicts)];
            }
            if ($codes === []) {
                continue;
            }
            if ($self === null) {
                $issues[] = [$page, IssueType::HreflangMissingSelf, sprintf('Lists %s but not %s', implode(', ', array_slice(array_keys($codes), 0, 5)), self::relative($page->url, $page->url))];
            }
            $languages = array_filter(array_keys($codes), static fn(string $c): bool => $c !== Hreflang::DEFAULT);
            if (count($languages) >= 2 && !isset($codes[Hreflang::DEFAULT])) {
                $issues[] = [$page, IssueType::HreflangMissingDefault, sprintf('%d language versions, no x-default', count($languages))];
            }
            if ($self !== null && $self !== Hreflang::DEFAULT && $page->htmlLang !== null && Hreflang::language($page->htmlLang) !== Hreflang::language($self)) {
                $issues[] = [$page, IssueType::HreflangLangMismatch, sprintf('html lang="%s", hreflang %s', $page->htmlLang, $self)];
            }
            $bad = [];
            $noReturn = [];
            foreach ($codes as $code => $urls) {
                foreach (array_keys($urls) as $url) {
                    $target = $byUrl[$url] ?? null;
                    if ($url === $page->url || $target === null || $target->state !== 'done') {
                        continue;
                    }
                    $why = match (true) {
                        $target->statusCode === null || $target->statusCode === 0 => 'not reachable',
                        $target->isRedirect() => sprintf('redirects (%d)', $target->statusCode),
                        $target->statusCode >= 400 => sprintf('HTTP %d', $target->statusCode),
                        !$target->isHtml() => null,
                        $target->noindex => 'noindex',
                        $target->canonical !== null && $target->canonical !== $target->url => 'canonical elsewhere',
                        default => null,
                    };
                    if ($why !== null) {
                        $bad[] = sprintf('%s → %s (%s)', $code, self::relative($url, $page->url), $why);
                        continue;
                    }
                    if ($target->isHtml() && $target->hreflang !== null && !in_array($page->url, array_column($target->hreflang, 'url'), true)) {
                        $noReturn[] = sprintf('%s → %s', $code, self::relative($url, $page->url));
                    }
                }
            }
            if ($bad !== []) {
                $issues[] = [$page, IssueType::HreflangBadTarget, self::listed($bad)];
            }
            if ($noReturn !== []) {
                $issues[] = [$page, IssueType::HreflangNoReturn, 'Not linking back: ' . self::listed($noReturn)];
            }
        }

        return $issues;
    }

    /**
     * The sitemap against the crawl (1.5.0). Listed pages that fail,
     * redirect, are noindex, name another canonical or are blocked by
     * robots.txt; and indexable, internally linked pages no sitemap lists.
     * The second check needs the whole sitemap: with as many listed pages as
     * the audit could take, it may have been cut off, so it is skipped.
     * Audits before 1.5.0 (inSitemap null) and sites without a sitemap are
     * not judged. Later pages of a paginated list and addresses with a query
     * are often left out of sitemaps on purpose and are not reported.
     *
     * @param list<AuditPage> $pages
     * @param array<int, int> $inbound
     * @return list<array{AuditPage, IssueType, string}>
     */
    private static function sitemap(array $pages, array $inbound, int $sitemapLimit): array
    {
        $listed = array_values(array_filter($pages, static fn(AuditPage $p): bool => $p->inSitemap === true));
        if ($listed === []) {
            return [];
        }
        $issues = [];
        foreach ($listed as $page) {
            if ($page->state === 'blocked') {
                $issues[] = [$page, IssueType::SitemapNotIndexable, 'Blocked by robots.txt'];
                continue;
            }
            if ($page->state !== 'done') {
                continue;
            }
            if ($page->statusCode === null || $page->statusCode === 0 || $page->statusCode >= 400) {
                $issues[] = [$page, IssueType::SitemapBroken, $page->statusCode ? 'HTTP ' . $page->statusCode : ($page->error ?? 'No answer')];
            } elseif ($page->isRedirect()) {
                $issues[] = [$page, IssueType::SitemapRedirect, sprintf('%d → %s', $page->statusCode, $page->redirectTo !== null ? self::relative($page->redirectTo, $page->url) : 'no Location header')];
            } elseif ($page->isHtml() && $page->noindex) {
                $issues[] = [$page, IssueType::SitemapNotIndexable, 'noindex'];
            } elseif ($page->isHtml() && $page->canonical !== null && $page->canonical !== $page->url) {
                $issues[] = [$page, IssueType::SitemapNotIndexable, 'Canonical points to ' . self::relative($page->canonical, $page->url)];
            }
        }
        if ($sitemapLimit < 1 || count($listed) >= $sitemapLimit) {
            return $issues;
        }
        foreach ($pages as $page) {
            if ($page->inSitemap !== false || $page->state !== 'done' || !$page->isHtml() || $page->noindex
                || ($page->canonical !== null && $page->canonical !== $page->url) || str_contains($page->url, '?')
                || (Pagination::pageNumber($page->url) ?? 1) > 1 || ($page->depth !== 0 && ($inbound[$page->id] ?? 0) === 0)) {
                continue;
            }
            $count = $inbound[$page->id] ?? 0;
            $issues[] = [$page, IssueType::MissingFromSitemap, $page->depth === 0 ? 'The start page' : sprintf('Linked from %d page%s', $count, $count === 1 ? '' : 's')];
        }

        return $issues;
    }

    /**
     * Up to three items, then how many more.
     *
     * @param list<string> $items
     */
    private static function listed(array $items): string
    {
        $more = count($items) - 3;

        return implode('; ', array_slice($items, 0, 3)) . ($more > 0 ? sprintf(' and %d more', $more) : '');
    }

    /**
     * Why a canonical target does not help the page (#31). A target the audit did
     * not crawl is not a finding: "names another address" already says so, and
     * an uncrawled URL is unknown, not broken.
     *
     * @param array<string, AuditPage> $byCanonical crawled pages by URL key
     * @return list<array{0: IssueType, 1: string}>
     */
    private static function canonicalProblems(AuditPage $page, array $byCanonical): array
    {
        $target = $page->canonical !== null ? ($byCanonical[self::urlKey($page->canonical)] ?? null) : null;
        if ($target === null) {
            return [];
        }
        if ($target->noindex) {
            return [[IssueType::CanonicalBroken, $target->url . ' is noindex']];
        }
        if ($target->redirectTo !== null || ($target->statusCode !== null && $target->statusCode >= 300 && $target->statusCode < 400)) {
            return [[IssueType::CanonicalBroken, $target->url . ' redirects to ' . ($target->redirectTo ?? 'another address')]];
        }
        if ($target->state !== 'done' || ($target->statusCode !== null && $target->statusCode >= 400)) {
            return [[IssueType::CanonicalBroken, $target->url . ' answers ' . ($target->statusCode !== null ? (string) $target->statusCode : 'with an error')]];
        }
        if ($target->canonical === null || $target->canonical === $target->url) {
            return [];
        }
        if (self::urlKey($target->canonical) === self::urlKey($page->url)) {
            return [[IssueType::CanonicalChain, 'Points at ' . $target->url . ', which points back at this page']];
        }

        return [[IssueType::CanonicalChain, sprintf('Points at %s, which points at %s', $target->url, $target->canonical)]];
    }

    /**
     * One page whatever the scheme, host case, "www.", default port, fragment or
     * trailing slash. The scheme is dropped on purpose: http and https versions
     * of an address are the same page for a canonical chain.
     */
    private static function urlKey(string $url): string
    {
        $parts = parse_url(trim($url));
        if ($parts === false) {
            return strtolower(trim($url));
        }
        $host = strtolower((string) ($parts['host'] ?? ''));
        $host = str_starts_with($host, 'www.') ? substr($host, 4) : $host;
        $port = isset($parts['port']) && !in_array((int) $parts['port'], [80, 443], true) ? ':' . $parts['port'] : '';
        $path = rtrim((string) ($parts['path'] ?? ''), '/');
        $query = isset($parts['query']) && $parts['query'] !== '' ? '?' . $parts['query'] : '';

        return $host . $port . ($path === '' ? '/' : $path) . $query;
    }

    /**
     * What the site does not state about who runs it (0.50.0), checked once
     * on the start page and the contact pages: Organization or
     * LocalBusiness markup, a phone number (tel: link or markup) and an
     * address. Reported on the start page; null when nothing is missing
     * or the start page was crawled before business details were read.
     *
     * @param list<AuditPage> $pages
     * @return array{AuditPage, string}|null
     */
    private static function missingBusinessDetails(array $pages): ?array
    {
        $home = null;
        $read = [];
        foreach ($pages as $page) {
            if ($page->state !== 'done' || !$page->isHtml() || $page->business === null) {
                continue;
            }
            if ($page->depth === 0) {
                $home = $page;
                $read[] = $page;
            } elseif (preg_match(self::CONTACT_PATH, (string) parse_url($page->url, PHP_URL_PATH)) === 1) {
                $read[] = $page;
            }
        }
        if ($home === null) {
            return null;
        }
        $types = array_merge(...array_map(static fn(AuditPage $p): array => [...($p->schemaTypes ?? []), ...($p->business['types'] ?? [])], $read));
        $missing = [];
        if (array_intersect($types, [...self::ORGANIZATION_TYPES, ...\SeoControlCenter\Domain\Local\NapCheck::LOCAL_TYPES]) === []) {
            $missing[] = 'Organization or LocalBusiness markup';
        }
        if (array_filter($read, static fn(AuditPage $p): bool => ($p->business['phones'] ?? []) !== []) === []) {
            $missing[] = 'a phone number (tel: link)';
        }
        if (array_filter($read, static fn(AuditPage $p): bool => ($p->business['address'] ?? null) !== null) === []) {
            $missing[] = 'an address in structured data';
        }
        if ($missing === []) {
            return null;
        }
        $checked = count($read) === 1 ? 'the home page (no contact page found)' : sprintf('the home page and %d contact page%s', count($read) - 1, count($read) === 2 ? '' : 's');

        return [$home, 'Not found on ' . $checked . ': ' . implode(', ', $missing)];
    }

    /**
     * What a page with structured data lacks for its own content (0.44.0): a
     * product (by its Open Graph type) without Product markup, or an article
     * (by its Open Graph type or address) without Article markup. Null when
     * nothing is missing or the kind of page is unknown.
     */
    private static function missingContentType(AuditPage $page): ?string
    {
        $types = $page->schemaTypes ?? [];
        $has = implode(', ', array_slice($types, 0, 3)) . (count($types) > 3 ? ' …' : '');
        if (in_array($page->ogType, ['product', 'og:product', 'product.item', 'product.group'], true) && array_intersect($types, AuditPage::PRODUCT_TYPES) === []) {
            return sprintf('Marked as a product (og:type) but its markup is only %s; add Product markup with price and availability', $has);
        }
        $article = $page->ogType === 'article' || \SeoControlCenter\Domain\Opportunities\Rules\ContentRefreshRule::article($page->url);
        if ($article && array_intersect($types, AuditPage::ARTICLE_TYPES) === [] && array_intersect($types, [...AuditPage::PRODUCT_TYPES, ...AuditPage::CATEGORY_TYPES]) === []) {
            return sprintf('An article (%s) whose markup is only %s; add Article or BlogPosting markup with author and dates', $page->ogType === 'article' ? 'og:type article' : 'by its address', $has);
        }

        return null;
    }

    /**
     * $url as a path when it is on the same scheme and host as $from.
     */
    private static function relative(string $url, string $from): string
    {
        $origin = (string) preg_replace('#^(https?://[^/]+).*$#', '$1', $from);

        return str_starts_with($url, $origin . '/') ? substr($url, strlen($origin)) : $url;
    }

    /**
     * 100 minus the share of checked addresses with an error (full weight)
     * or with warnings only (half weight); null when nothing could be fetched.
     *
     * @param list<AuditPage> $pages
     * @param list<array{pageId: int, type: IssueType, detail: ?string}> $issues
     * @return array{score: ?int, counts: array{error: int, warning: int, notice: int}}
     */
    private static function score(array $pages, array $issues): array
    {
        $counts = ['error' => 0, 'warning' => 0, 'notice' => 0];
        $worst = [];
        foreach ($issues as $issue) {
            $rank = $issue['type']->severityRank();
            match ($rank) {
                0 => $counts['error']++,
                1 => $counts['warning']++,
                default => $counts['notice']++,
            };
            $worst[$issue['pageId']] = min($worst[$issue['pageId']] ?? 2, $rank);
        }
        if (array_filter($pages, static fn(AuditPage $p): bool => $p->state === 'done') === []) {
            return ['score' => null, 'counts' => $counts];
        }
        $penalty = 0.0;
        foreach ($worst as $rank) {
            $penalty += match ($rank) {
                0 => 1.0,
                1 => 0.5,
                default => 0.0,
            };
        }

        $checked = count(array_filter($pages, static fn(AuditPage $p): bool => $p->state !== 'pending'));

        return ['score' => max(0, min(100, (int) round(100 * (1 - $penalty / max(1, $checked))))), 'counts' => $counts];
    }
}
