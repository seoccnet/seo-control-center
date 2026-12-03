<?php

declare(strict_types=1);

namespace SeoControlCenter\Tests\Unit\Alerts;

use PHPUnit\Framework\TestCase;
use SeoControlCenter\Modules\Alerts\AlertType;
use SeoControlCenter\Modules\Alerts\WebhookService;
use SeoControlCenter\Modules\Reports\ReportSections;

final class ModernAlertsAndReportSectionsTest extends TestCase
{
    public function testReportSectionsSupportsAiBacklinksLocalAndImpact(): void
    {
        $sections = ReportSections::fromInput(['search', 'ai_visibility', 'backlinks', 'local', 'impact']);
        self::assertTrue($sections->has('ai_visibility'));
        self::assertTrue($sections->has('backlinks'));
        self::assertTrue($sections->has('local'));
        self::assertTrue($sections->has('impact'));
    }

    public function testModernAlertTypesHaveLabelsAndDescriptions(): void
    {
        foreach ([AlertType::AiCrawlerBlocked, AlertType::ReviewCritical, AlertType::BrokenBacklinkTarget, AlertType::MeasurementReady] as $type) {
            self::assertNotSame('', $type->label());
            self::assertNotSame('', $type->description());
        }
    }

    public function testWebhookSignatureUsesHmacSha256(): void
    {
        $sig = WebhookService::sign('{"event":"scc.alert"}', 'my-secret');
        self::assertSame('sha256=' . hash_hmac('sha256', '{"event":"scc.alert"}', 'my-secret'), $sig);
    }
}
