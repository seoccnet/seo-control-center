<?php

declare(strict_types=1);

use SeoControlCenter\Core\Database\Connection;
use SeoControlCenter\Core\Database\Migrations\Migration;

/*
 * Retention windows for operational data (#42). The cleanup job reads these and
 * deletes in bounded batches; every window is an age, never a row count, so a
 * quiet install keeps everything and a busy one does not grow for ever.
 *
 * 0 means "keep forever" and is only allowed where losing the rows would hide
 * something a person may need to answer questions about (the audit log).
 */
return new class implements Migration {
    public function up(Connection $db): void
    {
        // audit_logs has (workspace_id, created_at), (actor_user_id, created_at) and
        // (action, created_at), none of which serves a global age-based delete, so a
        // full-table scan ran for every batch. system_events and mcp_write_requests
        // already carry a created_at index.
        $exists = (int) $db->fetchValue(
            "SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'audit_logs' AND INDEX_NAME = 'audit_logs_created'",
            [],
        );
        if ($exists === 0) {
            $db->statement('ALTER TABLE audit_logs ADD KEY audit_logs_created (created_at)');
        }
    }
};
