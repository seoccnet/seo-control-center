<?php

declare(strict_types=1);

namespace SeoControlCenter\Tests\Unit\SiteAudit;

use PHPUnit\Framework\TestCase;
use SeoControlCenter\Modules\Research\ResearchResult;
use SeoControlCenter\Modules\SiteAudit\RenderedFindings;

/** #32: what the browser rendered is compared with what the free crawl read. */
final class RenderedFindingsDiffTest extends TestCase
{
    public function testJavaScriptChangesAreNamedWithBothSides(): void
    {
        $result = self::rendered([[
            'url' => 'https://shop.test/a',
            'title' => 'Rendered title',
            'h1s' => ['Rendered heading'],
            'links' => ['https://shop.test/1', 'https://shop.test/2', 'https://shop.test/3', 'https://shop.test/4', 'https://shop.test/5', 'https://shop.test/6'],
            'canonical' => 'https://shop.test/other',
            'findings' => ['Noindex'],
        ]]);
        $raw = ['https://shop.test/a' => ['canonical' => 'https://shop.test/a', 'noindex' => false, 'title' => 'HTML title', 'h1' => 'HTML heading', 'internal_links' => 2]];

        $issues = RenderedFindings::diff($result, $raw);
        $byType = array_column($issues, null, 'type');

        self::assertSame(['rendered_browser_noindex_added', 'rendered_browser_canonical_changed', 'rendered_browser_title_changed', 'rendered_browser_h1_changed', 'rendered_browser_links_changed'], array_keys($byType));
        self::assertSame('notice', $byType['rendered_browser_noindex_added']['severity'], 'A JS difference is a notice, not a defect.');
        self::assertStringContainsString('HTML: https://shop.test/a', $byType['rendered_browser_canonical_changed']['examples'][0]);
        self::assertStringContainsString('rendered: https://shop.test/other', $byType['rendered_browser_canonical_changed']['examples'][0]);
        self::assertSame(1, $byType['rendered_browser_links_changed']['pages']);
    }

    public function testAMatchingPageAndAnUncrawledOneReportNothing(): void
    {
        $result = self::rendered([
            ['url' => 'https://shop.test/a', 'title' => 'Same', 'h1s' => ['Same heading'], 'links' => [], 'findings' => []],
            ['url' => 'https://shop.test/never-crawled', 'title' => 'Other', 'h1s' => ['Other'], 'links' => [], 'findings' => ['Noindex']],
        ]);
        $raw = ['https://shop.test/a' => ['canonical' => null, 'noindex' => false, 'title' => 'same', 'h1' => 'Same heading', 'internal_links' => 0]];

        self::assertSame([], RenderedFindings::diff($result, $raw), 'Case differences are not changes, and an uncrawled URL is unknown rather than different.');
    }

    public function testASmallLinkDifferenceIsNotAFinding(): void
    {
        $result = self::rendered([['url' => 'https://shop.test/a', 'links' => ['https://shop.test/1'], 'findings' => []]]);
        $raw = ['https://shop.test/a' => ['canonical' => null, 'noindex' => false, 'title' => null, 'h1' => null, 'internal_links' => 2]];

        self::assertSame([], RenderedFindings::diff($result, $raw), 'One or two links are noise, not a rendering difference.');
    }

    public function testNothingIsComparedWithoutAFetchedResult(): void
    {
        $raw = ['https://shop.test/a' => ['canonical' => null, 'noindex' => false, 'title' => 'x', 'h1' => null, 'internal_links' => 0]];

        self::assertSame([], RenderedFindings::diff(null, $raw));
        self::assertSame([], RenderedFindings::diff(self::rendered([], null), $raw), 'A run that never finished has nothing to compare.');
        self::assertSame([], RenderedFindings::diff(self::rendered([['url' => 'https://shop.test/a']]), []), 'Without a free audit there is no other side.');
    }

    /** @param list<array<string, mixed>> $items */
    private static function rendered(array $items, ?string $fetchedAt = '2026-10-16 08:00:00'): ResearchResult
    {
        return new ResearchResult(1, 'browser_audit', '', 'done', [], $items, null, '2026-10-16 07:00:00', $fetchedAt);
    }
}
