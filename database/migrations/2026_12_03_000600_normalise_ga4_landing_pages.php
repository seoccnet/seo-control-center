<?php

declare(strict_types=1);

use SeoControlCenter\Core\Database\Connection;
use SeoControlCenter\Core\Database\Migrations\Migration;

/*
 * Normalise ga4_landing_pages onto the pages dictionary (#43).
 *
 * The table repeated the full url VARCHAR(2048) and url_hash BINARY(32) on every
 * (project, date, page) row, so the primary key and the ga4_page index both
 * carried the address: roughly 2 KB of duplicated text per row on a real
 * install. It now holds page_id and joins pages, which already stores one row
 * per project and URL hash for Search Console.
 *
 * Every step is guarded, because a migration that fails halfway must be able to
 * finish on the next run rather than leave an install unable to upgrade:
 *  1. add page_id when it is missing,
 *  2. create a pages row for every URL only GA4 has seen (Search Console may
 *     never have reported it),
 *  3. fill page_id,
 *  4. only when no page_id is left NULL, rebuild the keys and drop the address.
 * Rows are never deleted and the numbers are never touched.
 */
return new class implements Migration {
    public function up(Connection $db): void
    {
        $column = static fn(string $name): int => (int) $db->fetchValue(
            "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ga4_landing_pages' AND COLUMN_NAME = ?",
            [$name],
        );

        if ($column('page_id') === 0) {
            $db->statement('ALTER TABLE ga4_landing_pages ADD COLUMN page_id BIGINT UNSIGNED NULL AFTER project_id');
        }
        if ($column('url') === 0) {
            return; // Already normalised.
        }

        // GA4 can report a landing page that Search Console never did, so the
        // dictionary has to exist before the rows can point at it.
        $db->statement('INSERT IGNORE INTO pages (project_id, url_hash, url, first_seen_at)
            SELECT project_id, url_hash, MIN(url), MIN(date)
              FROM ga4_landing_pages
             GROUP BY project_id, url_hash');
        $db->statement('UPDATE ga4_landing_pages g JOIN pages p ON p.project_id = g.project_id AND p.url_hash = g.url_hash SET g.page_id = p.id WHERE g.page_id IS NULL');

        $unresolved = (int) $db->fetchValue('SELECT COUNT(*) FROM ga4_landing_pages WHERE page_id IS NULL', []);
        if ($unresolved > 0) {
            return; // Leave the address in place rather than lose the row's URL.
        }

        $db->statement('ALTER TABLE ga4_landing_pages
            DROP INDEX ga4_page,
            DROP PRIMARY KEY,
            ADD PRIMARY KEY (project_id, date, page_id),
            ADD KEY ga4_page (project_id, page_id, date)');
        $db->statement('ALTER TABLE ga4_landing_pages DROP COLUMN url, DROP COLUMN url_hash');
        $db->statement('ALTER TABLE ga4_landing_pages MODIFY COLUMN page_id BIGINT UNSIGNED NOT NULL');
        $foreign = (int) $db->fetchValue(
            "SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ga4_landing_pages' AND CONSTRAINT_NAME = 'ga4_landing_pages_page_fk'",
            [],
        );
        if ($foreign === 0) {
            $db->statement('ALTER TABLE ga4_landing_pages ADD CONSTRAINT ga4_landing_pages_page_fk FOREIGN KEY (page_id) REFERENCES pages (id) ON DELETE CASCADE');
        }
    }
};
