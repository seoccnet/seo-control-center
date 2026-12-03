<?php

declare(strict_types=1);

namespace SeoControlCenter\Modules\System\Jobs;

use Psr\Log\LoggerInterface;
use SeoControlCenter\Core\Config\Config;
use SeoControlCenter\Core\Database\Connection;
use SeoControlCenter\Core\Queue\JobContext;
use SeoControlCenter\Core\Queue\JobHandler;
use SeoControlCenter\Core\Session\SessionConfig;
use SeoControlCenter\Core\Support\Clock;

/**
 * Hourly housekeeping: expired sessions (ADR-019), rate-limit buckets,
 * expired password-reset tokens, old scheduler slots and finished jobs, plus the
 * operational tables that otherwise grow for ever (#42): system events, the MCP
 * write cache, expired OAuth codes and refresh tokens, delivery records, stored
 * research lookups, the audit log and inactive AI conversations. Deletes in
 * bounded batches under a wall-clock deadline.
 */
final readonly class SystemCleanupJob implements JobHandler
{
    public const string TYPE = 'system.cleanup';

    private const int BATCH = 2000;

    public function __construct(
        private Connection $db,
        private SessionConfig $sessions,
        private Clock $clock,
        private LoggerInterface $logger,
        private Config $config = new Config([]),
    ) {}

    public function handle(array $payload, JobContext $context): void
    {
        $now = $this->clock->now();
        $fmt = static fn(\DateTimeImmutable $t): string => $t->format('Y-m-d H:i:s');
        // Each DELETE uses a range index and removes at most BATCH rows, so locks stay short.
        // A backlog (for example rate-limit buckets after a login flood) drains in repeated
        // batches until it is gone or the run's time is nearly used up.
        $deadline = time() + max(5, min(60, $context->secondsRemaining() - 10));

        $counts = [];
        $rules = [
            'sessions' => ['DELETE FROM sessions WHERE expires_at < ?', [$fmt($now)]],
            'idle_sessions' => ['DELETE FROM sessions WHERE last_activity_at < ?', [$fmt($now->modify(sprintf('-%d seconds', $this->sessions->idleTimeoutSeconds)))]],
            'rate_limit_buckets' => ['DELETE FROM rate_limit_buckets WHERE expires_at < ?', [$fmt($now)]],
            'password_resets' => ['DELETE FROM password_resets WHERE expires_at < ?', [$fmt($now->modify('-1 day'))]],
            'schedule_runs' => ['DELETE FROM schedule_runs WHERE created_at < ?', [$fmt($now->modify('-2 days'))]],
            'completed_jobs' => ["DELETE FROM jobs WHERE status = 'completed' AND finished_at < ?", [$fmt($now->modify('-7 days'))]],
            'failed_jobs' => ["DELETE FROM jobs WHERE status = 'failed' AND finished_at < ?", [$fmt($now->modify('-30 days'))]],
            // #42: operational tables that had no retention at all.
            'system_events' => ['DELETE FROM system_events WHERE created_at < ?', [$fmt($this->days($now, 'retention.system_event_days', 30))]],
            'mcp_write_requests' => ['DELETE FROM mcp_write_requests WHERE created_at < ?', [$fmt($this->days($now, 'retention.mcp_write_days', 7))]],
            'mcp_oauth_codes' => ['DELETE FROM mcp_oauth_codes WHERE expires_at < ?', [$fmt($this->hours($now, 'retention.oauth_expired_hours', 24))]],
            'mcp_oauth_refresh_tokens' => ['DELETE FROM mcp_oauth_refresh_tokens WHERE expires_at < ?', [$fmt($this->hours($now, 'retention.oauth_expired_hours', 24))]],
            'alert_webhook_deliveries' => ['DELETE FROM alert_webhook_deliveries WHERE created_at < ?', [$fmt($this->days($now, 'retention.delivery_days', 90))]],
            'digest_log' => ['DELETE FROM digest_log WHERE created_at < ?', [$fmt($this->days($now, 'retention.delivery_days', 90))]],
            'report_deliveries' => ['DELETE FROM report_deliveries WHERE created_at < ?', [$fmt($this->days($now, 'retention.delivery_days', 90))]],
            'research_results' => ['DELETE FROM research_results WHERE requested_at < ?', [$fmt($this->days($now, 'retention.research_days', 90))]],
            // Messages follow through the foreign key, so a conversation is one delete.
            'assistant_conversations' => ['DELETE FROM assistant_conversations WHERE updated_at < ?', [$fmt($this->days($now, 'retention.assistant_days', 180))]],
        ];
        // The audit log is the one table an operator may choose to keep for ever.
        $auditDays = $this->config->int('retention.audit_log_days', 365);
        if ($auditDays > 0) {
            $rules['audit_logs'] = ['DELETE FROM audit_logs WHERE created_at < ?', [$fmt($now->modify(sprintf('-%d days', $auditDays)))]];
        }

        foreach ($rules as $name => [$sql, $params]) {
            $counts[$name] = 0;
            do {
                $deleted = $this->db->execute($sql . ' LIMIT ' . self::BATCH, $params);
                $counts[$name] += $deleted;
            } while ($deleted === self::BATCH && time() < $deadline);
        }

        $this->logger->info('System cleanup finished', $counts);
    }

    private function days(\DateTimeImmutable $now, string $key, int $default): \DateTimeImmutable
    {
        return $now->modify(sprintf('-%d days', max(1, $this->config->int($key, $default))));
    }

    private function hours(\DateTimeImmutable $now, string $key, int $default): \DateTimeImmutable
    {
        return $now->modify(sprintf('-%d hours', max(1, $this->config->int($key, $default))));
    }
}
