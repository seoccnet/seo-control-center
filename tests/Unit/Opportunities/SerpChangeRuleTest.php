<?php

declare(strict_types=1);

namespace SeoControlCenter\Tests\Unit\Opportunities;

use PHPUnit\Framework\TestCase;
use SeoControlCenter\Domain\Opportunities\OpportunityType;
use SeoControlCenter\Domain\Opportunities\ProjectSignals;
use SeoControlCenter\Domain\Opportunities\Rules\SerpChangeRule;
use SeoControlCenter\Domain\SerpHistory\SerpChangeDetector;
use SeoControlCenter\Domain\SerpHistory\SerpEvent;

/** Results-page changes (#29): a page-type shift or a competitor moving above the site. */
final class SerpChangeRuleTest extends TestCase
{
    public function testAPageTypeShiftIsOneFindingPerSearch(): void
    {
        $signals = new ProjectSignals(serpEvents: [
            self::event('red shoes', SerpChangeDetector::FORMAT_SHIFT, 'category or listing page→product page', ['from' => 'category', 'to' => 'product']),
        ]);
        $found = (new SerpChangeRule())->evaluate($signals);

        self::assertCount(1, $found);
        self::assertSame(OpportunityType::SerpChange, $found[0]->type);
        self::assertSame('serp:red shoes', $found[0]->subject);
        self::assertSame('Google changed the page type for “red shoes”', $found[0]->title);
        self::assertNull($found[0]->estimatedClicks, 'A changed results page is not a click gain.');
        self::assertSame(30, $found[0]->impact, 'Without a volume the finding is still worth a review.');
        self::assertSame([], (new SerpChangeRule())->requires($found[0]), 'The stored events are the evidence.');
        $evidence = array_column($found[0]->evidence, 'value', 'label');
        self::assertStringContainsString('2026-10-06', $evidence['Checked on']);
        self::assertStringContainsString('No click gain is estimated', $evidence['Estimate']);
    }

    public function testACompetitorAboveUsCountsAndOneBelowDoesNot(): void
    {
        $above = self::event('blue shoes', SerpChangeDetector::COMPETITOR_ENTERED, 'rival.test', ['position' => 3, 'url' => 'https://rival.test/blue', 'above_you' => true]);
        $below = self::event('green shoes', SerpChangeDetector::COMPETITOR_ENTERED, 'rival.test', ['position' => 9, 'url' => 'https://rival.test/green', 'above_you' => false]);

        $found = (new SerpChangeRule())->evaluate(new ProjectSignals(serpEvents: [$above, $below]));
        self::assertCount(1, $found, 'Entering below where we rank changed nothing about our place.');
        self::assertSame('rival.test moved above you for “blue shoes”', $found[0]->title);
    }

    public function testBothEventsForOneSearchAreOneReasonToLook(): void
    {
        $signals = new ProjectSignals(serpEvents: [
            self::event('red shoes', SerpChangeDetector::FORMAT_SHIFT, 'category or listing page→product page', ['from' => 'category', 'to' => 'product']),
            self::event('red shoes', SerpChangeDetector::COMPETITOR_ENTERED, 'rival.test', ['position' => 2, 'url' => 'https://rival.test/red', 'above_you' => true]),
        ]);
        $found = (new SerpChangeRule())->evaluate($signals);

        self::assertCount(1, $found, 'One finding per search, not per event.');
        self::assertSame('Google changed the page type for “red shoes”', $found[0]->title);
        $evidence = array_column($found[0]->evidence, 'value', 'label');
        self::assertStringContainsString('product', $evidence['What changed']);
        self::assertStringContainsString('rival.test', $evidence['What changed'], 'The competitor is in the evidence even when the page type names the finding.');
    }

    public function testOnlyTheFirstTwentySearchesByCheckDateAreKept(): void
    {
        $events = [];
        for ($i = 0; $i < 25; ++$i) {
            $events[] = self::event('query ' . $i, SerpChangeDetector::FORMAT_SHIFT, 'article→product page', ['from' => 'article', 'to' => 'product']);
        }
        $found = (new SerpChangeRule())->evaluate(new ProjectSignals(serpEvents: $events));

        self::assertCount(20, $found);
        self::assertSame([], (new SerpChangeRule())->evaluate(new ProjectSignals()), 'Without stored events nothing is claimed.');
    }

    /** @param array<string, mixed> $detail */
    private static function event(string $keyword, string $kind, string $subject, array $detail): SerpEvent
    {
        return new SerpEvent($keyword, 'keyword-id', 'desktop', '2026-10-06', '2026-09-29', $kind, $subject, $detail);
    }
}
