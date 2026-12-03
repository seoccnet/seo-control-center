<?php

declare(strict_types=1);

namespace SeoControlCenter\Tests\Unit\ChangeBundles;

use PHPUnit\Framework\TestCase;
use SeoControlCenter\Domain\ChangeBundles\BundleRules;
use SeoControlCenter\Domain\Measurement\MeasurementResult;
use SeoControlCenter\Domain\Opportunities\OpportunityPrioritizer;
use SeoControlCenter\Domain\Opportunities\OpportunityType;
use SeoControlCenter\Domain\Opportunities\StoredOpportunity;

final class BundleRulesExtendedTest extends TestCase
{
    public function testVerifiesRedirectSchemaAndInternalLinks(): void
    {
        $edits = [
            ['field' => 'redirect', 'before' => '', 'after' => 'https://shop.test/new-url'],
            ['field' => 'schema', 'before' => '', 'after' => 'FAQPage'],
            ['field' => 'internal_links', 'before' => '', 'after' => 'https://shop.test/guide'],
        ];
        $live = [
            'url' => 'https://shop.test/old-url',
            'status' => 301,
            'location' => 'https://shop.test/new-url',
            'schema_types' => 'Article, FAQPage',
            'internal_links' => "https://shop.test/about\nhttps://shop.test/guide",
        ];

        $checks = BundleRules::verify($edits, [true, true, true], $live, null);
        self::assertSame('matched', $checks[0]['status']);
        self::assertSame('matched', $checks[1]['status']);
        self::assertSame('matched', $checks[2]['status']);
    }

    public function testMeasurementResultIncludesRevenueAndAioCitations(): void
    {
        self::assertArrayHasKey('revenue', MeasurementResult::METRICS);
        self::assertArrayHasKey('aio_citations', MeasurementResult::METRICS);
        self::assertContains('revenue', MeasurementResult::ANALYTICS);
    }

    public function testOpportunityPrioritizerWeightsByResultsLedgerWhenEnoughOutcomes(): void
    {
        $opp = new StoredOpportunity(
            publicId: '00000000-0000-0000-0000-000000000001',
            type: OpportunityType::LowCtr,
            title: 'Improve CTR',
            explanation: 'Summary',
            evidence: [],
            impact: 80,
            confidence: 80,
            effort: 2,
            priority: 40.0,
            status: StoredOpportunity::OPEN,
            firstDetectedAt: '2026-10-01 00:00:00',
            lastDetectedAt: '2026-10-10 00:00:00',
            subject: 'https://shop.test/a',
        );

        // Under 3 measured outcomes: untouched.
        self::assertSame(40.0, OpportunityPrioritizer::weightedPriority($opp, ['low_ctr' => ['measured' => 2, 'win_rate' => 1.0]]));
        // 100% win rate with >= 3 outcomes: 1.25x boost.
        self::assertSame(50.0, OpportunityPrioritizer::weightedPriority($opp, ['low_ctr' => ['measured' => 4, 'win_rate' => 1.0]]));
        // 0% win rate with >= 3 outcomes: 0.75x damping.
        self::assertSame(30.0, OpportunityPrioritizer::weightedPriority($opp, ['low_ctr' => ['measured' => 3, 'win_rate' => 0.0]]));
    }
}
