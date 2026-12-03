<?php

declare(strict_types=1);

namespace SeoControlCenter\Tests\Unit\InternalLinks;

use PHPUnit\Framework\TestCase;
use SeoControlCenter\Domain\InternalLinks\AnchorQuality;

/** Anchor quality (#31): an anchor should name the page it links to. */
final class AnchorQualityTest extends TestCase
{
    public function testGenericEmptyAndUrlAnchorsAreWeak(): void
    {
        foreach (['click here', 'Read more', '  HERE  ', 'this page', 'learn more', 'Details', '', '   ', 'https://shop.test/seeds', '/seeds', 'shop.test', 'www.shop.test'] as $anchor) {
            self::assertTrue(AnchorQuality::isWeak($anchor, 'https://shop.test/seeds'), '“' . $anchor . '” describes nothing.');
        }
        self::assertTrue(AnchorQuality::isWeak('https://shop.test/seeds', 'https://shop.test/seeds'), 'The target address as its own anchor is weak.');
        self::assertTrue(AnchorQuality::isWeak('/seeds', 'https://shop.test/seeds'));
        self::assertTrue(AnchorQuality::isWeak(null), 'No anchor text at all is weak.');
    }

    public function testDescribingAnchorsAreNotWeak(): void
    {
        foreach (['tomato seed varieties', 'how to grow tomatoes in cold climates', 'Sunflower seed mix', 'order seeds'] as $anchor) {
            self::assertFalse(AnchorQuality::isWeak($anchor, 'https://shop.test/seeds'), '“' . $anchor . '” names the target.');
        }
    }

    public function testSummarizeCountsPerLabelAndKeepsFewTargets(): void
    {
        $links = [
            ['anchor' => 'click here', 'url' => 'https://shop.test/a'],
            ['anchor' => 'Click here', 'url' => 'https://shop.test/b'],
            ['anchor' => 'read more', 'url' => 'https://shop.test/c'],
            ['anchor' => 'tomato seeds for sale', 'url' => 'https://shop.test/d'],
            ['anchor' => null, 'url' => 'https://shop.test/e'],
        ];
        $groups = AnchorQuality::summarize($links);

        self::assertSame(['click here', '(no text)', 'read more'], array_column($groups, 'anchor'), 'Most frequent first, then by label; a missing anchor has its own label.');
        self::assertSame([2, 1, 1], array_column($groups, 'count'), 'Case does not split a label.');
        self::assertSame(['https://shop.test/a', 'https://shop.test/b'], $groups[0]['targets']);
        self::assertSame([], array_values(array_filter($groups, static fn(array $g): bool => $g['anchor'] === 'tomato seeds for sale')), 'A describing anchor is not reported.');
    }

    public function testAPageNeedsThreeWeakLinksBeforeItIsReported(): void
    {
        /** @param list<array{anchor: ?string, url: string}> $links */
        $detect = static function (array $links): array {
            /** @var array<int, list<array{anchor: ?string, url: string}>> $anchors */
            $anchors = [1 => $links];

            return \SeoControlCenter\Modules\SiteAudit\IssueDetector::detect(
                [new \SeoControlCenter\Modules\SiteAudit\AuditPage(id: 1, url: 'https://shop.test/', depth: 0, state: 'done', statusCode: 200, contentType: 'text/html', title: 'Home page title', description: str_repeat('d', 80), h1Count: 1, wordCount: 500)],
                [],
                true,
                [],
                0,
                [],
                $anchors,
            )['issues'];
        };

        $two = [['anchor' => 'click here', 'url' => 'https://shop.test/a'], ['anchor' => 'read more', 'url' => 'https://shop.test/b']];
        self::assertSame([], array_values(array_filter($detect($two), static fn(array $i): bool => $i['type'] === \SeoControlCenter\Modules\SiteAudit\IssueType::WeakAnchor)), 'Two vague anchors are not a pattern.');

        $three = [...$two, ['anchor' => 'here', 'url' => 'https://shop.test/c']];
        $found = array_values(array_filter($detect($three), static fn(array $i): bool => $i['type'] === \SeoControlCenter\Modules\SiteAudit\IssueType::WeakAnchor));
        self::assertCount(1, $found);
        self::assertStringContainsString('3 links', (string) $found[0]['detail']);
        self::assertStringContainsString('“click here” × 1', (string) $found[0]['detail']);
    }
}
