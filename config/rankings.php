<?php

declare(strict_types=1);

/** @var SeoControlCenter\Core\Config\Environment $env */

return [
    // Rank history keeps position, URL and SERP features for ever (#41). The raw
    // SERP payload (top_results: 1-4 KB of JSON per keyword, device and day) and
    // the People-also-ask answers are only read for recent history, so they are
    // dropped after this many days and the row keeps its numbers.
    'serp_payload_days' => $env->int('RANKING_SERP_PAYLOAD_DAYS', 90),
    // Per-competitor daily positions. competitor_daily keeps the visibility
    // aggregate for ever, so these rows can go once they are old.
    'competitor_ranking_days' => $env->int('COMPETITOR_RANKING_DAYS', 400),
];
