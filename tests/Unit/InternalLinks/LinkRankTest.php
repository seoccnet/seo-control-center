<?php

declare(strict_types=1);

namespace SeoControlCenter\Tests\Unit\InternalLinks;

use PHPUnit\Framework\TestCase;
use SeoControlCenter\Domain\InternalLinks\LinkClass;
use SeoControlCenter\Domain\InternalLinks\LinkRank;

/** Link strength (#31): editorial links are worth more than a menu, and nofollow passes nothing. */
final class LinkRankTest extends TestCase
{
    public function testLinkClassesCarryDifferentWeights(): void
    {
        self::assertSame(1.0, LinkRank::weightFor(LinkClass::EDITORIAL));
        self::assertSame(0.4, LinkRank::weightFor(LinkClass::RELATED));
        self::assertSame(0.4, LinkRank::weightFor(LinkClass::PRODUCT));
        self::assertSame(0.1, LinkRank::weightFor(LinkClass::TEMPLATE));
        self::assertSame(0.5, LinkRank::weightFor(LinkClass::OTHER));
        self::assertSame(0.5, LinkRank::weightFor(null), 'An unknown class passes half: never nothing, never editorial.');
        self::assertSame(0.0, LinkRank::weightFor(LinkClass::EDITORIAL, true), 'rel=nofollow passes nothing.');
    }

    public function testRanksSumToOneAndIgnoreUnknownSelfAndZeroWeightEdges(): void
    {
        $ranks = LinkRank::ranks([1, 2, 3], [[1, 2], [2, 3], [3, 1], [3, 3], [1, 99], [1, 2, 0.0]]);

        self::assertEqualsWithDelta(1.0, array_sum($ranks), 1e-9);
        self::assertCount(3, $ranks);
    }

    public function testAnEditorialLinkKeepsMoreStrengthThanAMenuLink(): void
    {
        // Home links to /article in the text and to /menu from the template only.
        $ranks = LinkRank::ranks([1, 2, 3], [[1, 2, LinkRank::weightFor(LinkClass::EDITORIAL)], [1, 3, LinkRank::weightFor(LinkClass::TEMPLATE)], [2, 1], [3, 1]]);

        self::assertGreaterThan($ranks[3], $ranks[2], 'The page linked from the text is stronger than the one only in the menu.');
    }

    public function testANofollowInternalLinkPassesNothing(): void
    {
        $graph = [1, 2];
        $followed = LinkRank::ranks($graph, [[1, 2, LinkRank::weightFor(LinkClass::EDITORIAL)]]);
        $nofollowed = LinkRank::ranks($graph, [[1, 2, LinkRank::weightFor(LinkClass::EDITORIAL, true)]]);

        self::assertGreaterThan($nofollowed[2], $followed[2], 'A nofollowed internal link leaves the target as if it were not linked.');
        self::assertGreaterThan($nofollowed[1], $followed[2], 'The followed link actually moves strength.');
    }
}
