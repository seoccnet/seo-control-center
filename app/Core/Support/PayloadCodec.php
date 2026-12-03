<?php

declare(strict_types=1);

namespace SeoControlCenter\Core\Support;

/**
 * Stored JSON payloads that are worth compressing (#44).
 *
 * Several tables keep large, highly repetitive JSON in a text column: research
 * results, AI transcripts, Lighthouse diagnostics and comparison snapshots.
 * gzip takes 70-85% off them, but gzip output is binary and those columns are
 * utf8mb4 TEXT, which cannot hold it. So the encoded form is a marker plus
 * base64, which is ASCII whatever the payload: still a third of the original
 * size, and readable by the same column.
 *
 * Rows written before this existed have no marker and are returned unchanged, so
 * a read never has to know when a row was written. A payload that would not
 * shrink is stored as it is, because the marker costs a few bytes and there is
 * no point paying them for nothing.
 */
final class PayloadCodec
{
    /** Every encoded value starts with this, which no JSON document does. */
    public const string PREFIX = 'gz1:';
    private const int LEVEL = 6;
    /** Below this, the marker and the base64 padding are not worth it. */
    private const int MIN_BYTES = 512;

    /** Encodes a JSON string for storage; returns it unchanged when compression would not help. */
    public static function encode(?string $json): ?string
    {
        if ($json === null || strlen($json) < self::MIN_BYTES || str_starts_with($json, self::PREFIX)) {
            return $json;
        }
        $gz = gzencode($json, self::LEVEL);
        if ($gz === false) {
            return $json;
        }
        $encoded = self::PREFIX . base64_encode($gz);

        return strlen($encoded) < strlen($json) ? $encoded : $json;
    }

    /** Returns the JSON a stored value holds, decoding only when it was encoded. */
    public static function decode(?string $stored): ?string
    {
        if ($stored === null || !str_starts_with($stored, self::PREFIX)) {
            return $stored;
        }
        $gz = base64_decode(substr($stored, strlen(self::PREFIX)), true);
        if ($gz === false) {
            return $stored;
        }
        $json = gzdecode($gz);

        // A payload that will not decode is left as it is: the caller's JSON parse
        // then treats it as absent, which is what an unreadable row is.
        return $json === false ? $stored : $json;
    }

    public static function isEncoded(?string $stored): bool
    {
        return $stored !== null && str_starts_with($stored, self::PREFIX);
    }
}
