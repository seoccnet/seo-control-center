<?php

declare(strict_types=1);

use SeoControlCenter\Core\Database\Connection;
use SeoControlCenter\Core\Database\Migrations\Migration;

/*
 * Internal nofollow links (#31): whether a crawled internal link carries
 * rel="nofollow", so the link graph can pass no strength through it and the
 * audit can flag it. Audits crawled before this column read as followed,
 * which is what they were assumed to be.
 */
return new class implements Migration {
    public function up(Connection $db): void
    {
        $exists = (int) $db->fetchValue(
            "SELECT COUNT(*) FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'site_audit_links' AND COLUMN_NAME = 'nofollow'",
            [],
        );
        if ($exists === 0) {
            $db->statement('ALTER TABLE site_audit_links ADD COLUMN nofollow TINYINT(1) NOT NULL DEFAULT 0');
        }
    }
};
