<?php

declare(strict_types=1);

namespace SeoControlCenter\Tests\Integration;

use SeoControlCenter\Core\Support\PayloadCodec;
use SeoControlCenter\Domain\Comparison\Analysis;
use SeoControlCenter\Domain\Comparison\AnalysisRepository;
use SeoControlCenter\Domain\Projects\ProjectRepository;
use SeoControlCenter\Modules\Assistant\ConversationRepository;

/**
 * #44: the big stored JSON payloads are compressed on write and read back the
 * same, while rows written before compression still read.
 */
final class PayloadCompressionTest extends FullStackTestCase
{
    public function testAssistantTranscriptsAreCompressedAndStillRead(): void
    {
        $owner = $this->createUser('owner@acme.test', 'Acme');
        self::assertNotNull($owner['workspace']);
        $conversations = $this->app->make(ConversationRepository::class);
        $conversation = $conversations->create($owner['workspace']->id, $owner['user']->id);

        // A tool result repeated the way a real transcript does: same keys, same words.
        $content = [['type' => 'tool_result', 'content' => json_encode(array_fill(0, 120, ['url' => 'https://shop.test/seeds', 'position' => 4, 'title' => 'Sunflower seeds for cold climates']), JSON_THROW_ON_ERROR)]];
        $conversations->append($conversation->id, 'user', $content, 10, null);

        $stored = (string) $this->db->fetchValue('SELECT content FROM assistant_messages WHERE conversation_id = ?', [$conversation->id]);
        self::assertTrue(PayloadCodec::isEncoded($stored), 'A large transcript is stored compressed.');
        self::assertLessThan(strlen(json_encode($content, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)) / 2, strlen($stored));

        $messages = $conversations->messages($conversation->id, 10);
        self::assertCount(1, $messages);
        self::assertSame('user', $messages[0]['role']);
        self::assertSame($content, $messages[0]['content'], 'The transcript reads back exactly.');

        // A row written before compression has no marker and must still read.
        $legacy = json_encode([['type' => 'text', 'text' => 'an older message']], JSON_THROW_ON_ERROR);
        $this->db->execute("INSERT INTO assistant_messages (conversation_id, role, content, created_at) VALUES (?, 'assistant', ?, '2026-10-10 10:00:00')", [$conversation->id, $legacy]);
        $all = $conversations->messages($conversation->id, 10);
        self::assertCount(2, $all);
        self::assertSame([['type' => 'text', 'text' => 'an older message']], $all[1]['content']);
    }

    public function testComparisonColumnsStayPlainJson(): void
    {
        // competitor_analyses.results, pages and verdict are JSON-typed columns, so
        // MySQL validates them: an encoded payload is rejected outright (#44). Those
        // columns need a type change before they can be compressed, which is why they
        // are not in this change.
        $owner = $this->createUser('owner@acme.test', 'Acme');
        self::assertNotNull($owner['workspace']);
        $id = '0192f0a0-0000-7000-8000-000000000401';
        $this->db->execute("INSERT INTO projects (public_id, workspace_id, name, primary_domain, timezone, created_at, updated_at) VALUES (?, ?, 'Shop', 'shop.test', 'UTC', UTC_TIMESTAMP(), UTC_TIMESTAMP())", [$id, $owner['workspace']->id]);
        $project = $this->app->make(ProjectRepository::class)->findInWorkspace($owner['workspace']->id, $id);
        self::assertNotNull($project);
        $repo = $this->app->make(AnalysisRepository::class);
        $publicId = $repo->queue($project, '0192f0a0-0000-7000-8000-0000000000f1', 'sunflower guide', 'sunflower guide', ['sunflower guide'], 900.0, Analysis::STORED, 2840, 'en', $owner['user']->id, '2026-10-16 08:00:00');
        $outline = [];
        for ($i = 0; $i < 60; ++$i) {
            $outline[] = ['level' => 2, 'text' => 'How to grow sunflowers in a cold northern climate, part ' . $i];
        }
        $pages = ['https://a.test/grow' => ['url' => 'https://a.test/grow', 'state' => 'ok', 'title' => 'Grow', 'outline' => $outline, 'wordCount' => 1200]];
        $repo->complete($publicId, [], null, null, $pages, [], null, '2026-10-16 08:03:00');

        $stored = (string) $this->db->fetchValue('SELECT pages FROM competitor_analyses WHERE public_id = ?', [$publicId]);
        self::assertFalse(PayloadCodec::isEncoded($stored), 'A JSON column holds JSON.');
        $analysis = $repo->find($project, $publicId);
        self::assertNotNull($analysis);
        self::assertSame(60, count($analysis->pages['https://a.test/grow']->outline), 'The outline reads back whole.');
    }

}
