<?php

declare(strict_types=1);

use SeoControlCenter\Core\Database\Connection;
use SeoControlCenter\Core\Database\Migrations\Migration;

/*
 * Schema and index storage savings (#43), all forward-only and safe to re-run:
 *
 * - jobs_claim (status, queue, available_at, priority) is redundant next to
 *   jobs_claim_order (status, queue, priority, available_at). Every queue query
 *   filters status and queue first and then either orders by available_at for
 *   one priority (the claim) or groups by priority (the candidate scan), which
 *   jobs_claim_order serves; the old index only adds write cost to every
 *   enqueue, claim, heartbeat and delete.
 * - The domain columns of ai_mention_history, backlink_history and
 *   ai_overview_references are utf8mb4 VARCHAR(255), so one index entry can take
 *   1,020 bytes. Domains are ASCII (IDNs are stored punycode), and the rest of
 *   the schema already uses VARCHAR(253) ascii_general_ci, matching
 *   competitors.domain and projects.primary_domain.
 *
 * The column conversion is skipped, never forced, when a row holds a character
 * ASCII cannot represent: failing the migration would block the upgrade, and a
 * unicode domain is a data problem to fix, not something to truncate.
 */
return new class implements Migration {
    public function up(Connection $db): void
    {
        $hasClaim = (int) $db->fetchValue(
            "SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'jobs' AND INDEX_NAME = 'jobs_claim'",
            [],
        );
        if ($hasClaim > 0) {
            $db->statement('ALTER TABLE jobs DROP INDEX jobs_claim');
        }

        foreach (['ai_mention_history', 'backlink_history', 'ai_overview_references'] as $table) {
            $charset = $db->fetchValue(
                "SELECT CHARACTER_SET_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = 'domain'",
                [$table],
            );
            if (!is_string($charset) || $charset === 'ascii') {
                continue;
            }
            // A value that is not printable ASCII would make the ALTER fail halfway.
            $foreign = (int) $db->fetchValue(sprintf("SELECT COUNT(*) FROM %s WHERE domain REGEXP '[^ -~]' LIMIT 1", $table), []);
            if ($foreign > 0) {
                continue;
            }
            $db->statement(sprintf(
                'ALTER TABLE %s MODIFY COLUMN domain VARCHAR(253) CHARACTER SET ascii COLLATE ascii_general_ci NOT NULL',
                $table,
            ));
        }
    }
};
