<?php

declare(strict_types=1);

namespace SeoControlCenter\Tests\Unit\Pages;

use PHPUnit\Framework\TestCase;
use SeoControlCenter\Domain\WebVitals\WebVitalRecord;
use SeoControlCenter\Modules\Pages\PageImprovements;

final class WebVitalsAndImprovementsTest extends TestCase
{
    public function testWebVitalRecordDistinguishesPoorNeedsImprovementAndTtfb(): void
    {
        $poor = new WebVitalRecord('https://shop.test', 4500.0, 150.0, 0.05, '2026-10-01', '2026-10-28', '2026-10-29 00:00:00', ttfb: 1900.0, scope: 'origin');
        self::assertSame('poor', $poor->severity());
        self::assertSame(['LCP', 'TTFB'], $poor->poorMetrics());
        self::assertSame('origin', $poor->toArray()['scope']);
        self::assertSame(1900.0, $poor->toArray()['ttfb_ms']);

        $needsWork = new WebVitalRecord('https://shop.test', 2800.0, 150.0, 0.05, '2026-10-01', '2026-10-28', '2026-10-29 00:00:00', ttfb: 900.0);
        self::assertSame('needs_improvement', $needsWork->severity());
        self::assertSame([], $needsWork->poorMetrics());
        self::assertSame(['LCP', 'TTFB'], $needsWork->needsWork());
    }

    public function testPageImprovementsElevatesPoorVitalsAndIndexingBlockers(): void
    {
        $poor = new WebVitalRecord('https://shop.test/a', 4600.0, 600.0, 0.3, '2026-10-01', '2026-10-28', '2026-10-29 00:00:00');
        $items = (new PageImprovements())->recommend([
            'issues' => [],
            'traffic_comparison' => ['available' => false],
            'search_queries' => [],
            'rankings' => [],
            'internal_link_suggestions' => [],
            'cannibalization' => [],
            'opportunities' => [],
            'web_vitals' => $poor,
            'inspection' => ['not_indexed' => true, 'canonical_mismatch' => true, 'rich_result_errors' => false],
        ]);

        self::assertSame('indexing_blocker', $items[0]['id']);
        self::assertSame('core_web_vitals', $items[1]['id']);
    }
}
