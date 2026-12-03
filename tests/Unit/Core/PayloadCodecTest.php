<?php

declare(strict_types=1);

namespace SeoControlCenter\Tests\Unit\Core;

use PHPUnit\Framework\TestCase;
use SeoControlCenter\Core\Support\PayloadCodec;

/** #44: stored JSON is optionally gzipped behind a marker, and old rows still read. */
final class PayloadCodecTest extends TestCase
{
    public function testLargeRepetitiveJsonRoundTripsAndShrinks(): void
    {
        $json = json_encode(array_fill(0, 200, ['url' => 'https://shop.test/seeds', 'position' => 4, 'title' => 'Sunflower seeds for cold climates']), JSON_THROW_ON_ERROR);
        $encoded = PayloadCodec::encode($json);

        self::assertNotNull($encoded);
        self::assertTrue(PayloadCodec::isEncoded($encoded));
        self::assertLessThan(strlen($json) / 2, strlen($encoded), 'A repetitive payload loses more than half its bytes.');
        self::assertSame($json, PayloadCodec::decode($encoded));
    }

    public function testSmallAndAlreadyEncodedValuesAreLeftAlone(): void
    {
        self::assertSame('{"a":1}', PayloadCodec::encode('{"a":1}'), 'A tiny payload is not worth a marker.');
        self::assertNull(PayloadCodec::encode(null));
        self::assertNull(PayloadCodec::decode(null));

        $json = str_repeat('{"k":"v"},', 200);
        $once = PayloadCodec::encode($json);
        self::assertSame($once, PayloadCodec::encode($once), 'Encoding twice does not nest.');
    }

    public function testRowsWrittenBeforeCompressionStillRead(): void
    {
        $legacy = '{"items":[{"url":"https://shop.test/a"}]}';
        self::assertFalse(PayloadCodec::isEncoded($legacy));
        self::assertSame($legacy, PayloadCodec::decode($legacy), 'No marker means the stored text is the JSON.');
    }

    public function testACorruptPayloadIsReturnedRatherThanThrown(): void
    {
        $corrupt = PayloadCodec::PREFIX . 'not base64 at all ###';

        self::assertSame($corrupt, PayloadCodec::decode($corrupt), 'The caller parses JSON and treats garbage as absent.');
    }

    public function testIncompressibleDataIsStoredAsItIs(): void
    {
        // Random bytes in base64: gzip cannot shrink it, so the marker would only cost space.
        $random = base64_encode(random_bytes(2000));
        self::assertSame($random, PayloadCodec::encode($random));
    }
}
