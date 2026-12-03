<?php

declare(strict_types=1);

namespace SeoControlCenter\Tests\Unit\Forecasting;

use PHPUnit\Framework\TestCase;
use SeoControlCenter\Modules\BotLogs\BotLogService;
use SeoControlCenter\Modules\Forecasting\ForecastCalibration;
use SeoControlCenter\Modules\Forecasting\ForecastEngine;
use SeoControlCenter\Modules\Forecasting\ForecastSeries;
use SeoControlCenter\Modules\Indexing\IndexingService;

final class ForecastAndDiagnosticsTest extends TestCase
{
    public function testAnnualModelScalesForYearOverYearGrowth(): void
    {
        $values = [];
        $start = new \DateTimeImmutable('2025-01-01');
        for ($i = 0; $i < 420; $i++) {
            $d = $start->modify('+' . $i . ' days')->format('Y-m-d');
            // 2x YoY growth with strong seasonal bump around day 40-50 of year
            $dayOfYear = (int) (new \DateTimeImmutable($d))->format('z');
            $base = ($dayOfYear >= 40 && $dayOfYear <= 55) ? 200.0 : 100.0;
            $values[$d] = $i >= 365 ? $base * 2.0 : $base;
        }
        $engine = new ForecastEngine();
        $result = $engine->predict(new ForecastSeries('clicks', 'Clicks', 'gsc', $values), '2026-02-24', 7);
        self::assertNotEmpty($result['points']);
        foreach ($result['points'] as $point) {
            self::assertGreaterThan(150.0, $point);
        }
    }

    public function testConformalAnomalyTriggersOnThreeConsecutiveBreaches(): void
    {
        $alert = ForecastCalibration::anomalyAlert([
            ['date' => '2026-10-01', 'prediction' => 100.0, 'actual' => 95.0],
            ['date' => '2026-10-02', 'prediction' => 100.0, 'actual' => 70.0],
            ['date' => '2026-10-03', 'prediction' => 100.0, 'actual' => 65.0],
            ['date' => '2026-10-04', 'prediction' => 100.0, 'actual' => 60.0],
        ], 20.0, 3);

        self::assertSame(['direction' => 'below', 'days' => 3, 'from' => '2026-10-02', 'to' => '2026-10-04'], $alert);
    }

    public function testCrawlBudgetWasteQuantifiesWastedBuckets(): void
    {
        $report = BotLogService::crawlBudgetWaste([
            ['path' => '/good', 'status' => 200, 'hits' => 50],
            ['path' => '/old', 'status' => 301, 'hits' => 20],
            ['path' => '/missing', 'status' => 404, 'hits' => 10],
            ['path' => '/tag/a', 'status' => 200, 'hits' => 10],
            ['path' => '/search?sort=asc', 'status' => 200, 'hits' => 10],
        ], [
            '/tag/a' => ['noindex' => true, 'canonical_elsewhere' => false],
        ]);

        self::assertSame(100, $report['total_hits']);
        self::assertSame(50, $report['wasted_hits']);
        self::assertSame(50.0, $report['waste_percent']);
        self::assertSame(10, $report['buckets']['noindex']);
        self::assertSame(10, $report['buckets']['parameter_urls']);
    }

    public function testIndexingExclusionDiagnosisFlagsThinOrphanNearDuplicate(): void
    {
        $causes = IndexingService::diagnoseExclusion('Crawled - currently not indexed', 5, 0, 120, true);
        self::assertCount(4, $causes);
        self::assertSame([], IndexingService::diagnoseExclusion('Submitted and indexed', 5, 0, 120, true));
    }
}
