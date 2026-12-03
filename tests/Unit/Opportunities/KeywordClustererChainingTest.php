<?php

declare(strict_types=1);

namespace SeoControlCenter\Tests\Unit\Opportunities;

use PHPUnit\Framework\TestCase;
use SeoControlCenter\Domain\Opportunities\KeywordClusterer;

/** #32: a keyword joins a topic only when it fits the topic's head, not just its neighbour. */
final class KeywordClustererChainingTest extends TestCase
{
    public function testAKeywordCannotReachATopicThroughAnotherKeyword(): void
    {
        // A–B share "tomato seed" and B–C share "tomato storage", but A and C have
        // one word in common. Single linkage used to merge all three.
        $result = (new KeywordClusterer())->cluster([
            'tomato seed germination' => 900.0,
            'tomato seed storage' => 300.0,
            'tomato storage tips' => 100.0,
        ]);

        self::assertSame('tomato seed germination', $result['tomato seed storage']['label'], 'The pair that shares two words still belongs together.');
        self::assertNotSame($result['tomato seed germination']['label'], $result['tomato storage tips']['label'], 'C does not belong to A through B.');
        self::assertSame('tomato storage tips', $result['tomato storage tips']['label'], 'C becomes a topic of its own.');
    }

    public function testTheHeadIsTheKeywordWithTheMostDemand(): void
    {
        // The same three keywords with C as the head. Complete linkage is conservative:
        // B fits both A and C, so whichever pair forms first, the third stays out.
        $result = (new KeywordClusterer())->cluster([
            'tomato seed germination' => 100.0,
            'tomato seed storage' => 300.0,
            'tomato storage tips' => 900.0,
        ]);

        self::assertNotSame($result['tomato storage tips']['label'], $result['tomato seed germination']['label'], 'A does not join C through B.');
        self::assertSame($result['tomato seed germination']['label'], $result['tomato seed storage']['label'], 'B stays with the keyword it merged with first.');
        self::assertSame(2, max(array_column($result, 'size')), 'No topic holds all three.');
    }
}
