<?php

declare(strict_types=1);

namespace SeoControlCenter\Tests\Integration;

use DateTimeImmutable;
use Psr\Log\NullLogger;
use SeoControlCenter\Core\Config\Config;
use SeoControlCenter\Core\Database\Migrations\Migrator;
use SeoControlCenter\Core\Queue\JobContext;
use SeoControlCenter\Core\Session\SessionConfig;
use SeoControlCenter\Core\Support\FrozenClock;
use SeoControlCenter\Domain\Mcp\McpTokenRepository;
use SeoControlCenter\Modules\System\Jobs\SystemCleanupJob;

/**
 * #42: every operational table has an age-based window, and the audit log can be
 * kept for ever by setting its window to 0.
 */
final class SystemRetentionTest extends FullStackTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        (new Migrator($this->db, [dirname(__DIR__, 2) . '/database/migrations'], new NullLogger()))->migrate();
    }

    public function testOperationalTablesArePrunedByAge(): void
    {
        $owner = $this->createUser('owner@acme.test', 'Acme');
        self::assertNotNull($owner['workspace']);
        $ws = $owner['workspace']->id;
        $user = $owner['user']->id;
        $publicId = '0190f2a4-7b3c-7d2e-9c1a-2b3c4d5e6f90';
        $this->db->execute("INSERT INTO projects (public_id, workspace_id, name, primary_domain, timezone, created_at, updated_at) VALUES (?, ?, 'Shop', 'shop.test', 'UTC', UTC_TIMESTAMP(), UTC_TIMESTAMP())", [$publicId, $ws]);
        $project = (int) $this->db->fetchValue('SELECT id FROM projects WHERE public_id = ?', [$publicId]);
        $now = new DateTimeImmutable('2026-10-10 10:00:00 UTC');
        $ago = static fn(int $days): string => $now->modify(sprintf('-%d days', $days))->format('Y-m-d H:i:s');

        // system_events: 30 days.
        $this->db->execute('INSERT INTO system_events (event_type, severity, message, created_at) VALUES (?, ?, ?, ?)', ['cron', 'info', 'old', $ago(40)]);
        $this->db->execute('INSERT INTO system_events (event_type, severity, message, created_at) VALUES (?, ?, ?, ?)', ['cron', 'info', 'new', $ago(10)]);

        // audit_logs: 365 days, and 0 keeps everything.
        $this->db->execute("INSERT INTO audit_logs (workspace_id, actor_type, action, outcome, created_at) VALUES (?, 'system', 'test.old', 'success', ?)", [$ws, $ago(400)]);
        $this->db->execute("INSERT INTO audit_logs (workspace_id, actor_type, action, outcome, created_at) VALUES (?, 'system', 'test.new', 'success', ?)", [$ws, $ago(300)]);

        // digest_log: 90 days.
        $this->db->execute('INSERT INTO digest_log (user_id, workspace_id, week, created_at) VALUES (?, ?, ?, ?)', [$user, $ws, '2025-W01', $ago(120)]);
        $this->db->execute('INSERT INTO digest_log (user_id, workspace_id, week, created_at) VALUES (?, ?, ?, ?)', [$user, $ws, '2026-W40', $ago(10)]);

        // report_deliveries: 90 days.
        $this->db->execute("INSERT INTO report_deliveries (project_id, period, kind, recipients, failed, created_at) VALUES (?, '2025-01', 'scheduled', 1, 0, ?)", [$project, $ago(120)]);
        $this->db->execute("INSERT INTO report_deliveries (project_id, period, kind, recipients, failed, created_at) VALUES (?, '2026-10', 'scheduled', 1, 0, ?)", [$project, $ago(10)]);

        // research_results: 90 days.
        $this->db->execute("INSERT INTO research_results (project_id, workspace_id, kind, subject, status, params, requested_at) VALUES (?, ?, 'ranked', 'old subject', 'done', '{}', ?)", [$project, $ws, $ago(120)]);
        $this->db->execute("INSERT INTO research_results (project_id, workspace_id, kind, subject, status, params, requested_at) VALUES (?, ?, 'ranked', 'new subject', 'done', '{}', ?)", [$project, $ws, $ago(10)]);

        // assistant_conversations: 180 days, messages follow by cascade.
        $this->db->execute('INSERT INTO assistant_conversations (public_id, workspace_id, user_id, created_at, updated_at) VALUES (?, ?, ?, ?, ?)', ['0190f2a4-7b3c-7d2e-9c1a-2b3c4d5e6fa1', $ws, $user, $ago(200), $ago(200)]);
        $old = (int) $this->db->fetchValue('SELECT id FROM assistant_conversations WHERE public_id = ?', ['0190f2a4-7b3c-7d2e-9c1a-2b3c4d5e6fa1']);
        $this->db->execute("INSERT INTO assistant_messages (conversation_id, role, content, created_at) VALUES (?, 'user', 'old chat', ?)", [$old, $ago(200)]);
        $this->db->execute('INSERT INTO assistant_conversations (public_id, workspace_id, user_id, created_at, updated_at) VALUES (?, ?, ?, ?, ?)', ['0190f2a4-7b3c-7d2e-9c1a-2b3c4d5e6fa2', $ws, $user, $ago(5), $ago(5)]);

        // alerts and their webhook deliveries: 90 days on the delivery record.
        $this->db->execute("INSERT INTO alerts (public_id, workspace_id, project_id, type, fingerprint, title, `lines`, url, created_at, sent_at) VALUES (?, ?, ?, 'rank_drop', 'fp-old', 'Old alert', 'line', '/x', ?, ?)", ['0190f2a4-7b3c-7d2e-9c1a-2b3c4d5e6fb1', $ws, $project, $ago(120), $ago(120)]);
        $oldAlert = (int) $this->db->fetchValue('SELECT id FROM alerts WHERE public_id = ?', ['0190f2a4-7b3c-7d2e-9c1a-2b3c4d5e6fb1']);
        $this->db->execute("INSERT INTO alerts (public_id, workspace_id, project_id, type, fingerprint, title, `lines`, url, created_at, sent_at) VALUES (?, ?, ?, 'rank_drop', 'fp-new', 'New alert', 'line', '/x', ?, ?)", ['0190f2a4-7b3c-7d2e-9c1a-2b3c4d5e6fb2', $ws, $project, $ago(10), $ago(10)]);
        $newAlert = (int) $this->db->fetchValue('SELECT id FROM alerts WHERE public_id = ?', ['0190f2a4-7b3c-7d2e-9c1a-2b3c4d5e6fb2']);
        $this->db->execute("INSERT INTO alert_webhook_deliveries (alert_id, project_id, webhook_public_id, status, created_at) VALUES (?, ?, 'wh-1', 'sent', ?)", [$oldAlert, $project, $ago(120)]);
        $this->db->execute("INSERT INTO alert_webhook_deliveries (alert_id, project_id, webhook_public_id, status, created_at) VALUES (?, ?, 'wh-1', 'sent', ?)", [$newAlert, $project, $ago(10)]);

        // mcp_write_requests: 7 days.
        $token = $this->app->make(McpTokenRepository::class)->create($ws, $user, 'Claude', hash('sha256', 'scc_ret', true), 'scc_ret', [], null, 60, null);
        $this->db->execute("INSERT INTO mcp_write_requests (token_id, tool, request_id, arguments_hash, created_at) VALUES (?, 'annotation_create', 'old', ?, ?)", [$token->id, hash('sha256', 'a', true), $ago(10)]);
        $this->db->execute("INSERT INTO mcp_write_requests (token_id, tool, request_id, arguments_hash, created_at) VALUES (?, 'annotation_create', 'new', ?, ?)", [$token->id, hash('sha256', 'b', true), $ago(1)]);

        // OAuth codes and refresh tokens: expired by more than the 24-hour grace.
        $clientId = '0190f2a4-7b3c-7d2e-9c1a-2b3c4d5e6fc1';
        $this->db->execute("INSERT INTO mcp_oauth_clients (client_id, name, redirect_uris, auth_method, created_at) VALUES (?, 'Claude', '[\"https://claude.ai/cb\"]', 'none', ?)", [$clientId, $ago(400)]);
        $client = (int) $this->db->fetchValue('SELECT id FROM mcp_oauth_clients WHERE client_id = ?', [$clientId]);
        foreach ([['old code', $ago(3)], ['fresh code', $now->modify('+1 hour')->format('Y-m-d H:i:s')]] as [$label, $expires]) {
            $this->db->execute("INSERT INTO mcp_oauth_codes (code_hash, client_id, user_id, workspace_id, scopes, redirect_uri, code_challenge, expires_at) VALUES (?, ?, ?, ?, '[]', 'https://claude.ai/cb', 'challenge', ?)", [hash('sha256', $label, true), $client, $user, $ws, $expires]);
            $this->db->execute("INSERT INTO mcp_oauth_refresh_tokens (token_hash, client_id, user_id, workspace_id, scopes, expires_at, created_at) VALUES (?, ?, ?, ?, '[]', ?, ?)", [hash('sha256', 'r-' . $label, true), $client, $user, $ws, $expires, $ago(1)]);
        }

        // Defaults: audit log 365 days.
        $this->cleanup($now, new Config([]));

        $count = fn(string $sql, array $params = []): int => (int) $this->db->fetchValue($sql, $params);
        self::assertSame(['new'], array_column($this->db->fetchAll('SELECT message FROM system_events'), 'message'), '30 days of system events.');
        self::assertSame(['test.new'], array_column($this->db->fetchAll("SELECT action FROM audit_logs WHERE action LIKE 'test.%'"), 'action'), '365 days of audit log.');
        self::assertSame(['2026-W40'], array_column($this->db->fetchAll('SELECT week FROM digest_log'), 'week'), '90 days of digest records.');
        self::assertSame(['2026-10'], array_column($this->db->fetchAll('SELECT period FROM report_deliveries'), 'period'), '90 days of report deliveries.');
        self::assertSame(['new subject'], array_column($this->db->fetchAll('SELECT subject FROM research_results'), 'subject'), '90 days of stored research.');
        self::assertSame(['0190f2a4-7b3c-7d2e-9c1a-2b3c4d5e6fa2'], array_column($this->db->fetchAll('SELECT public_id FROM assistant_conversations'), 'public_id'), '180 days of AI conversations.');
        self::assertSame(0, $count('SELECT COUNT(*) FROM assistant_messages WHERE conversation_id = ?', [$old]), 'Messages go with their conversation.');
        self::assertSame([$newAlert], array_column($this->db->fetchAll('SELECT alert_id FROM alert_webhook_deliveries'), 'alert_id'), '90 days of delivery records; the alert itself stays.');
        self::assertSame(2, $count('SELECT COUNT(*) FROM alerts'), 'Alerts are not pruned: there is no read or resolved state to key on.');
        self::assertSame(['new'], array_column($this->db->fetchAll('SELECT request_id FROM mcp_write_requests'), 'request_id'), '7 days of the MCP write cache.');
        self::assertSame(1, $count('SELECT COUNT(*) FROM mcp_oauth_codes'), 'An expired code goes after the grace period.');
        self::assertSame(1, $count('SELECT COUNT(*) FROM mcp_oauth_refresh_tokens'));

        // A window of 0 keeps the audit log for ever.
        $this->db->execute("INSERT INTO audit_logs (workspace_id, actor_type, action, outcome, created_at) VALUES (?, 'system', 'test.ancient', 'success', ?)", [$ws, $ago(5000)]);
        $this->cleanup($now, new Config(['retention' => ['audit_log_days' => 0]]));
        self::assertSame(1, $count("SELECT COUNT(*) FROM audit_logs WHERE action = 'test.ancient'"), 'AUDIT_LOG_RETENTION_DAYS=0 disables the audit prune.');
    }

    private function cleanup(DateTimeImmutable $now, Config $config): void
    {
        $job = new SystemCleanupJob($this->db, new SessionConfig(), new FrozenClock($now), new NullLogger(), $config);
        $job->handle([], new JobContext('job', SystemCleanupJob::TYPE, 1, 3, static fn(): bool => true, time() + 50));
    }
}
