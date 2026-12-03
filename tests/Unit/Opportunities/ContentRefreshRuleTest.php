<?php

declare(strict_types=1);

namespace SeoControlCenter\Tests\Unit\Opportunities;

use PHPUnit\Framework\TestCase;
use SeoControlCenter\Domain\Opportunities\OpportunityType;
use SeoControlCenter\Domain\Opportunities\PlaybookLibrary;
use SeoControlCenter\Domain\Opportunities\ProjectSignals;
use SeoControlCenter\Domain\Opportunities\Rules\ContentRefreshRule;
use SeoControlCenter\Domain\SearchConsole\DimensionRow;
use SeoControlCenter\Domain\SearchConsole\Metrics;

/** Refresh aging content (0.41.0): articles with demand whose sitemap date is over a year old. */
final class ContentRefreshRuleTest extends TestCase
{
    public function testAgingArticlesWithDemandAreFoundAndOthersAreLeftAlone(): void
    {
        $pages = [
            new DimensionRow('https://s.test/blog/mold-guide', new Metrics(120, 4000, 6.2)),
            new DimensionRow('https://s.test/blog/fresh-guide', new Metrics(90, 3000, 5.0)),
            new DimensionRow('https://s.test/blog/no-date', new Metrics(80, 2500, 7.0)),
            new DimensionRow('https://s.test/blog/quiet', new Metrics(1, 120, 9.0)),
            new DimensionRow('https://s.test/blog/deep', new Metrics(5, 900, 34.0)),
            new DimensionRow('https://s.test/seeds/blue-dream', new Metrics(200, 9000, 4.0)),
            new DimensionRow('https://s.test/blog/topics/mold', new Metrics(30, 1000, 8.0)),
            new DimensionRow('https://s.test/blog', new Metrics(300, 8000, 3.0)),
        ];
        $old = ['https://s.test/blog/mold-guide' => '2024-08-01', 'https://s.test/blog/fresh-guide' => '2026-06-01', 'https://s.test/blog/quiet' => '2023-01-01', 'https://s.test/blog/deep' => '2023-01-01', 'https://s.test/seeds/blue-dream' => '2022-01-01', 'https://s.test/blog/topics/mold' => '2022-01-01', 'https://s.test/blog' => '2022-01-01'];
        $signals = new ProjectSignals(searchConsoleWindow: '2026-09-27 – 2026-10-24', pages: $pages, analysisDate: '2026-10-25', pageUpdates: $old);
        $found = (new ContentRefreshRule())->evaluate($signals);

        self::assertSame(['page:https://s.test/blog/mold-guide'], array_map(static fn($o): string => $o->subject, $found), 'Fresh, undated, quiet, out-of-reach, product, archive and folder pages are left alone.');
        $refresh = $found[0];
        self::assertSame(OpportunityType::ContentRefresh, $refresh->type);
        self::assertSame('/blog/mold-guide was last updated 2 years ago and still gets 4,000 impressions', $refresh->title);
        self::assertContains(['label' => 'Last updated', 'value' => '2024-08-01 (sitemap last-modified date)'], $refresh->evidence);
        self::assertNull($refresh->estimatedClicks, 'No click gain is invented.');
        self::assertSame([], (new ContentRefreshRule())->evaluate(new ProjectSignals(pages: $pages, analysisDate: '2026-10-25')), 'Without sitemap dates nothing is assumed old.');

        $plan = (new PlaybookLibrary())->for(OpportunityType::ContentRefresh, $refresh->subject, $refresh->evidence);
        self::assertSame(['content_refresh', 'tested', 'Tested repeatedly'], [$plan->key, $plan->tested, $plan->testedLabel()]);
        self::assertStringContainsString('last updated on 2024-08-01', $plan->items('When it applies')[0]);
        self::assertStringContainsString('Do not only change the date', $plan->cautions[0]);
    }

    /** #29: a slow decline is found without an old sitemap date, and outside article folders. */
    public function testASlowDeclineIsFoundWhateverTheFolderAndWithoutAnOldDate(): void
    {
        $decline = [
            'url' => 'https://s.test/seeds/blue-dream',
            'clicks' => [400, 300, 220, 160],
            'drop' => 0.6,
            'lost' => 80,
            'cause' => 'rankings',
            'positionBefore' => 4.0,
            'positionNow' => 9.5,
            'impressionsBefore' => 9000,
            'impressionsNow' => 8200,
        ];
        $signals = new ProjectSignals(
            searchConsoleWindow: '2026-09-27 – 2026-10-24',
            // A product page with a fresh sitemap date: the ageing check alone would skip it.
            pages: [new DimensionRow('https://s.test/seeds/blue-dream', new Metrics(40, 8200, 9.5))],
            analysisDate: '2026-10-25',
            pageUpdates: ['https://s.test/seeds/blue-dream' => '2026-09-01'],
            slowDecline: [$decline],
        );
        $found = (new ContentRefreshRule())->evaluate($signals);

        self::assertCount(1, $found);
        self::assertSame('page:https://s.test/seeds/blue-dream', $found[0]->subject);
        self::assertSame('/seeds/blue-dream lost about 80 clicks a quarter for a year', $found[0]->title);
        $evidence = array_column($found[0]->evidence, 'value', 'label');
        self::assertStringContainsString('Clicks per quarter: 400 → 300 → 220 → 160', $evidence['Slow decline']);
        self::assertStringContainsString('It lost positions', $evidence['Apparent cause']);
        self::assertSame(['search_console'], (new ContentRefreshRule())->requires($found[0]), 'A decline needs no sitemap date.');
        self::assertSame(['search_console', 'page_dates'], (new ContentRefreshRule())->requires(null), 'The ageing check still needs the sitemap date.');

        // The same page qualifies twice: one finding, and it is the decline one.
        $both = new ProjectSignals(
            searchConsoleWindow: '2026-09-27 – 2026-10-24',
            pages: [new DimensionRow('https://s.test/blog/old-guide', new Metrics(40, 900, 9.0))],
            analysisDate: '2026-10-25',
            pageUpdates: ['https://s.test/blog/old-guide' => '2023-01-01'],
            slowDecline: [['url' => 'https://s.test/blog/old-guide'] + $decline],
        );
        $deduped = (new ContentRefreshRule())->evaluate($both);
        self::assertCount(1, $deduped);
        self::assertContains('Slow decline', array_column($deduped[0]->evidence, 'label'));

        // A page that has already fallen to zero clicks is not a refresh.
        self::assertSame([], (new ContentRefreshRule())->evaluate(new ProjectSignals(slowDecline: [['clicks' => [400, 300, 200, 0]] + $decline])));
    }

    public function testEveryPlanSaysHowWellTestedItsKindOfChangeIs(): void
    {
        $library = new PlaybookLibrary();
        $levels = [];
        foreach ([[OpportunityType::LowCtr, 'query:x'], [OpportunityType::ClickErosion, 'query:x'], [OpportunityType::LinkBuilding, 'spam:domains'], [OpportunityType::SiteIssue, 'site:missing_title'], [OpportunityType::SiteIssue, 'site:missing_author'], [OpportunityType::Indexing, 'indexing:https://s.test/a']] as [$type, $subject]) {
            $plan = $library->for($type, $subject);
            $levels[$plan->key] = $plan->tested;
            self::assertArrayHasKey($plan->tested, \SeoControlCenter\Domain\Opportunities\Playbook::TESTED);
            self::assertSame($plan->testedLabel(), $plan->toArray()['tested_label']);
        }
        self::assertSame(['low_ctr' => 'tested', 'click_erosion' => 'early', 'link_building:spam' => 'varies', 'site:missing_title' => 'guidance', 'site:missing_author' => 'tested', 'indexing' => 'guidance'], $levels);
    }
}
