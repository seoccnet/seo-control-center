<?php

declare(strict_types=1);

/** @var SeoControlCenter\Core\Config\Environment $env */

return [
    // Operational events shown in System Health.
    'system_event_days' => $env->int('SYSTEM_EVENT_RETENTION_DAYS', 30),
    // The MCP write idempotency cache: an agent that retries a call a week later
    // is starting a new task, not repeating the old one.
    'mcp_write_days' => $env->int('MCP_WRITE_RETENTION_DAYS', 7),
    // OAuth codes and refresh tokens are deleted once expired, plus this grace.
    'oauth_expired_hours' => $env->int('MCP_OAUTH_EXPIRED_HOURS', 24),
    // Delivery records: webhook deliveries, weekly digests and report sends.
    'delivery_days' => $env->int('DELIVERY_LOG_RETENTION_DAYS', 90),
    // Stored research lookups (ranked, gaps, ideas). Re-running one costs money,
    // so this is the one window a busy install may want to raise.
    'research_days' => $env->int('RESEARCH_RETENTION_DAYS', 90),
    // The audit log (SECURITY.md). 0 keeps it forever; anything else is an age.
    'audit_log_days' => $env->int('AUDIT_LOG_RETENTION_DAYS', 365),
    // AI assistant conversations and, by cascade, their messages.
    'assistant_days' => $env->int('ASSISTANT_RETENTION_DAYS', 180),
];
