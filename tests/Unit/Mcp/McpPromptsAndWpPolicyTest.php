<?php

declare(strict_types=1);

namespace SeoControlCenter\Tests\Unit\Mcp;

use PHPUnit\Framework\TestCase;
use SeoControlCenter\Modules\Assistant\AssistantService;
use SeoControlCenter\Modules\Assistant\AssistantTools;

final class McpPromptsAndWpPolicyTest extends TestCase
{
    public function testAssistantToolsIncludesConfirmedMcpWriteTools(): void
    {
        self::assertContains('change_bundle_draft', AssistantTools::CONFIRMED_MCP_WRITES);
        self::assertContains('content_brief_create', AssistantTools::CONFIRMED_MCP_WRITES);
        self::assertContains('annotation_create', AssistantTools::CONFIRMED_MCP_WRITES);
        self::assertContains('seo_task_save', AssistantTools::CONFIRMED_MCP_WRITES);
    }

    public function testAssistantForModelRetainsUpToSixTurns(): void
    {
        $messages = [];
        for ($i = 1; $i <= 7; $i++) {
            $messages[] = ['role' => 'user', 'content' => [['type' => 'text', 'text' => 'Question ' . $i]]];
            $messages[] = ['role' => 'assistant', 'content' => [['type' => 'text', 'text' => 'Answer ' . $i]]];
        }
        $trimmed = AssistantService::forModel($messages);
        $userTurns = array_values(array_filter($trimmed, static fn(array $m): bool => $m['role'] === 'user'));
        self::assertCount(6, $userTurns);
        self::assertSame('Question 2', $userTurns[0]['content'][0]['text']);
    }
}
