<?php

declare(strict_types=1);

use SeoControlCenter\Core\Database\Connection;
use SeoControlCenter\Core\Database\Migrations\Migration;

/*
 * Where an external link sits and whether it is followed (#31). The audit
 * already stored one row per external link with its URL and status; without
 * the page region and rel it could not tell an editorial citation from a
 * followed footer link that passes equity out of the site on every page.
 * Audits crawled before read as "no region", which is not evidence of a leak.
 */
return new class implements Migration {
    public function up(Connection $db): void
    {
        $columns = [
            ['place', 'ADD COLUMN place VARCHAR(8) CHARACTER SET ascii COLLATE ascii_bin NULL'],
            ['nofollow', 'ADD COLUMN nofollow TINYINT(1) NOT NULL DEFAULT 0'],
        ];
        foreach ($columns as [$column, $change]) {
            $exists = (int) $db->fetchValue(
                "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'site_audit_resource_refs' AND COLUMN_NAME = ?",
                [$column],
            );
            if ($exists === 0) {
                $db->statement('ALTER TABLE site_audit_resource_refs ' . $change);
            }
        }
    }
};
