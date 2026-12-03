<?php

declare(strict_types=1);

namespace SeoControlCenter\Tests\Integration;

use Psr\Log\NullLogger;
use SeoControlCenter\Core\Database\Migrations\Migrator;

/**
 * #43: one redundant queue index fewer, and ascii domain keys that cost a quarter
 * of the index space.
 */
final class SchemaStorageTest extends DatabaseTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        (new Migrator($this->db, [dirname(__DIR__, 2) . '/database/migrations'], new NullLogger()))->migrate();
    }

    public function testRedundantQueueIndexIsDroppedAndTheClaimStillUsesTheOrderedOne(): void
    {
        $indexes = array_values(array_unique(array_column(
            $this->db->fetchAll("SELECT INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'jobs' AND INDEX_NAME LIKE 'jobs_%'"),
            'INDEX_NAME',
        )));
        self::assertNotContains('jobs_claim', $indexes, 'The overlapping (status, queue, available_at, priority) index is gone.');
        self::assertContains('jobs_claim_order', $indexes, 'The index the claim query uses stays.');
        self::assertContains('jobs_reserved', $indexes, 'The reservation-expiry sweep keeps its index.');
        self::assertContains('jobs_finished', $indexes, 'The finished-job cleanup keeps its index.');

        // A few rows, so the optimizer has something to plan against.
        for ($i = 0; $i < 5; ++$i) {
            $this->db->execute(
                "INSERT INTO jobs (public_id, queue, type, payload, priority, status, available_at, created_at, updated_at)
                 VALUES (?, 'default', 'test', '{}', 0, 'queued', '2026-10-10 09:00:00', '2026-10-10 09:00:00', '2026-10-10 09:00:00')",
                [sprintf('0190f2a4-7b3c-7d2e-9c1a-2b3c4d5e%04d', $i)],
            );
        }
        $plan = $this->db->fetchAll(
            "EXPLAIN SELECT id FROM jobs WHERE status = 'queued' AND queue = 'default' AND priority = 0 AND available_at <= '2026-10-10 10:00:00' ORDER BY available_at, id LIMIT 1",
        );
        self::assertSame('jobs_claim_order', $plan[0]['key'] ?? null, 'The claim query is served by (status, queue, priority, available_at) alone.');

        // And it still returns the right row.
        $claimed = $this->db->fetchValue(
            "SELECT id FROM jobs WHERE status = 'queued' AND queue = 'default' AND priority = 0 AND available_at <= '2026-10-10 10:00:00' ORDER BY available_at, id LIMIT 1",
        );
        self::assertNotNull($claimed);
    }

    public function testDomainKeysAreAsciiAndTighter(): void
    {
        foreach (['ai_mention_history', 'backlink_history', 'ai_overview_references'] as $table) {
            $column = $this->db->fetchAll(
                "SELECT CHARACTER_SET_NAME, COLLATION_NAME, CHARACTER_MAXIMUM_LENGTH FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = 'domain'",
                [$table],
            )[0];
            self::assertSame('ascii', $column['CHARACTER_SET_NAME'], $table . '.domain is ASCII, like competitors.domain.');
            self::assertSame('ascii_general_ci', $column['COLLATION_NAME']);
            self::assertSame(253, (int) $column['CHARACTER_MAXIMUM_LENGTH'], $table . '.domain keeps the longest hostname a DNS name can be.');
        }
    }

    public function testGa4LandingPagesReferenceTheDictionary(): void
    {
        $columns = array_column(
            $this->db->fetchAll("SELECT COLUMN_NAME, IS_NULLABLE FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ga4_landing_pages'"),
            'IS_NULLABLE',
            'COLUMN_NAME',
        );
        self::assertArrayNotHasKey('url', $columns, 'The address lives in pages, not on every daily row (#43).');
        self::assertArrayNotHasKey('url_hash', $columns, 'Nor does the hash.');
        self::assertSame('NO', $columns['page_id'] ?? null, 'Every daily row must point at a page.');

        $primary = array_values(array_filter(
            $this->db->fetchAll("SELECT COLUMN_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ga4_landing_pages' AND INDEX_NAME = 'PRIMARY' ORDER BY SEQ_IN_INDEX"),
            static fn(array $row): bool => true,
        ));
        self::assertSame(['project_id', 'date', 'page_id'], array_column($primary, 'COLUMN_NAME'), 'One row per project, day and page.');
        self::assertSame(1, (int) $this->db->fetchValue(
            "SELECT COUNT(*) FROM information_schema.TABLE_CONSTRAINTS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'ga4_landing_pages' AND CONSTRAINT_NAME = 'ga4_landing_pages_page_fk'",
        ), 'Deleting a page row takes its GA4 rows with it.');
    }

    public function testTheMigrationCanRunTwice(): void
    {
        // Both steps are guarded by information_schema checks, so a re-run is a no-op
        // rather than an error: a half-applied upgrade is not a dead install.
        $migration = require dirname(__DIR__, 2) . '/database/migrations/2026_12_03_000500_tighten_indexes_and_domain_keys.php';
        $migration->up($this->db);
        $migration->up($this->db);

        self::assertSame(0, (int) $this->db->fetchValue("SELECT COUNT(*) FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'jobs' AND INDEX_NAME = 'jobs_claim'"));
        self::assertSame('ascii', $this->db->fetchValue("SELECT CHARACTER_SET_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'backlink_history' AND COLUMN_NAME = 'domain'"));
    }
}
