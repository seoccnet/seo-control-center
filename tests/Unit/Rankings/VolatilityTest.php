<?php

declare(strict_types=1);

namespace SeoControlCenter\Tests\Unit\Rankings;

use PHPUnit\Framework\TestCase;
use SeoControlCenter\Domain\Rankings\Volatility;

/** Ranking volatility (#29): levels and the confidence they cost a single finding. */
final class VolatilityTest extends TestCase
{
    public function testLevelsFollowTheProjectsOwnMovement(): void
    {
        self::assertSame(Volatility::CALM, Volatility::level(0.4, 3.0), 'Half a place is calm whatever the usual movement.');
        self::assertSame(Volatility::CALM, Volatility::level(3.0, 3.0));
        self::assertSame(Volatility::MOVING, Volatility::level(5.0, 3.0));
        self::assertSame(Volatility::TURBULENT, Volatility::level(8.0, 3.0));
        self::assertSame(Volatility::UNKNOWN, Volatility::level(8.0, null), 'Without ten days of history nothing is claimed.');
    }

    public function testATurbulentDayCostsConfidence(): void
    {
        self::assertSame(-15, Volatility::confidencePenalty(Volatility::TURBULENT), 'A drop when most keywords moved says little about one page.');
        self::assertSame(-5, Volatility::confidencePenalty(Volatility::MOVING));
        self::assertSame(0, Volatility::confidencePenalty(Volatility::CALM), 'A calm day makes the same drop a real signal.');
        self::assertSame(0, Volatility::confidencePenalty(Volatility::UNKNOWN), 'Unknown volatility is not evidence against the finding.');
    }
}
