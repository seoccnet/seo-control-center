<?php

declare(strict_types=1);

use SeoControlCenter\Core\Database\Connection;
use SeoControlCenter\Core\Database\Migrations\Migration;

/*
 * The target URLs of a link-gap research result, separate from its items (#44).
 *
 * PdoPageRepository builds the page catalogue by reading research_results.items
 * with JSON_TABLE. That makes the column un-compressible while the URLs live only
 * inside it, because the query cannot open a gzipped payload. The URLs themselves
 * are a short list of strings, so they get their own small JSON column and the
 * heavy items column is free to be encoded.
 *
 * The backfill runs while the existing rows are still plain JSON; the new write
 * path fills the column from then on.
 */
return new class implements Migration {
    public function up(Connection $db): void
    {
        $exists = (int) $db->fetchValue(
            "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'research_results' AND COLUMN_NAME = 'target_urls'",
            [],
        );
        if ($exists === 0) {
            $db->statement('ALTER TABLE research_results ADD COLUMN target_urls JSON NULL AFTER items');
        }

        $db->statement("UPDATE research_results
            SET target_urls = JSON_EXTRACT(items, '$[*].target_url')
          WHERE kind IN ('bl_links', 'bl_lost_links')
            AND target_urls IS NULL
            AND items IS NOT NULL
            AND JSON_VALID(items)");
    }
};
