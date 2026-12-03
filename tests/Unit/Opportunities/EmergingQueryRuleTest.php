<?php

declare(strict_types=1);

namespace SeoControlCenter\Tests\Unit\Opportunities;

use PHPUnit\Framework\TestCase;
use SeoControlCenter\Domain\Opportunities\OpportunityType;
use SeoControlCenter\Domain\Opportunities\ProjectSignals;
use SeoControlCenter\Domain\Opportunities\Rules\EmergingQueryRule;
use SeoControlCenter\Domain\SearchConsole\Metrics;

/** Emerging searches (#29): new, untracked, non-brand, and below the top five. */
final class EmergingQueryRuleTest extends TestCase
{
    public function testOnlyNewUntrackedSearchesWithRoomToMoveAreReported(): void
    {
        $room = new Metrics(6, 400, 9.0);
        $signals = new ProjectSignals(
            searchConsoleWindow: '2026-09-27 – 2026-10-24',
            emergingQueries: [
                ['query' => 'solar panel bird guard', 'metrics' => $room, 'firstTime' => true, 'tracked' => false],
                ['query' => 'seen last year', 'metrics' => $room, 'firstTime' => false, 'tracked' => false],
                ['query' => 'already tracked', 'metrics' => $room, 'firstTime' => true, 'tracked' => true],
                ['query' => 'already top five', 'metrics' => new Metrics(20, 400, 4.0), 'firstTime' => true, 'tracked' => false],
                ['query' => 'too small to matter', 'metrics' => new Metrics(1, 5, 9.0), 'firstTime' => true, 'tracked' => false],
            ],
        );
        $found = (new EmergingQueryRule())->evaluate($signals);

        self::assertCount(1, $found, 'A tracked search, an old search, a top-five position and a tiny sample are all left out.');
        $opportunity = $found[0];
        self::assertSame(OpportunityType::EmergingQuery, $opportunity->type);
        self::assertSame('query:solar panel bird guard', $opportunity->subject);
        self::assertSame('“solar panel bird guard” is a new search; you already rank 9', $opportunity->title);
        self::assertNotNull($opportunity->estimatedClicks);
        self::assertGreaterThan(0.0, $opportunity->estimatedClicks);
        self::assertSame(['search_console'], (new EmergingQueryRule())->requires($opportunity), 'A new search needs only Search Console.');
        $evidence = array_column($opportunity->evidence, 'value', 'label');
        self::assertStringContainsString('no impressions in the twelve months before 2026-09-27 – 2026-10-24', $evidence['First seen']);
        self::assertStringContainsString('before the results settle', $opportunity->explanation);
    }

    public function testBrandSearchesBelongToTheBrandRule(): void
    {
        $signals = new ProjectSignals(
            searchConsoleWindow: '2026-09-27 – 2026-10-24',
            brandNames: ['acme'],
            emergingQueries: [
                ['query' => 'acme garden hose', 'metrics' => new Metrics(6, 400, 9.0), 'firstTime' => true, 'tracked' => false],
            ],
        );

        self::assertSame([], (new EmergingQueryRule())->evaluate($signals), 'Owning a brand search is BrandSearchRule’s job.');
        self::assertSame([], (new EmergingQueryRule())->evaluate(new ProjectSignals()), 'No stored new queries means nothing is claimed.');
    }
}
