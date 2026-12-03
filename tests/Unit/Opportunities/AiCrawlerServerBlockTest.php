<?php

declare(strict_types=1);

namespace SeoControlCenter\Tests\Unit\Opportunities;

use PHPUnit\Framework\TestCase;
use SeoControlCenter\Domain\AiVisibility\AiCrawlerCheck;
use SeoControlCenter\Domain\AiVisibility\AiCrawlers;
use SeoControlCenter\Domain\Opportunities\ProjectSignals;
use SeoControlCenter\Domain\Opportunities\Rules\AiCrawlerRule;

/** #33: robots.txt can allow a crawler that the server then refuses. */
final class AiCrawlerServerBlockTest extends TestCase
{
    public function testAnAllowedCrawlerRefusedByTheServerIsReported(): void
    {
        $rule = new AiCrawlerRule();
        $found = $rule->evaluate(new ProjectSignals(
            aiCrawlers: self::check([['token' => 'OAI-SearchBot', 'state' => AiCrawlers::ALLOWED]]),
            botLogs: [['bot' => 'openai', 'label' => 'ChatGPT search and users', 'forbidden' => 12, 'throttled' => 3, 'seen' => '2026-10-16 23:59:00']],
        ));

        self::assertCount(1, $found);
        self::assertSame(AiCrawlerRule::SERVER_SUBJECT, $found[0]->subject);
        self::assertSame('Your server refused ChatGPT search and users', $found[0]->title);
        self::assertStringContainsString('12 requests with 403 and 3 with 429', $found[0]->explanation);
        self::assertStringContainsString('log ending 2026-10-16', $found[0]->explanation);
        self::assertSame(55, $found[0]->impact, 'Ten or more refusals is worth more than a handful.');
        $evidence = array_column($found[0]->evidence, 'value', 'label');
        self::assertSame('12 requests', $evidence['403 Forbidden']);
        self::assertSame('3 requests', $evidence['429 Too many requests']);
    }

    public function testARefusedCrawlerThatRobotsAlsoBlocksIsNotDoubleReported(): void
    {
        $rule = new AiCrawlerRule();
        $found = $rule->evaluate(new ProjectSignals(
            aiCrawlers: self::check([['token' => 'OAI-SearchBot', 'state' => AiCrawlers::BLOCKED]]),
            botLogs: [['bot' => 'openai', 'label' => 'ChatGPT search and users', 'forbidden' => 40, 'throttled' => 0, 'seen' => '2026-10-16 23:59:00']],
        ));

        self::assertCount(1, $found, 'The robots.txt finding already covers it.');
        self::assertSame(AiCrawlerRule::SUBJECT, $found[0]->subject);
    }

    public function testNothingIsClaimedWithoutALogOrWithoutARobotsCheck(): void
    {
        $rule = new AiCrawlerRule();
        self::assertSame([], $rule->evaluate(new ProjectSignals(
            aiCrawlers: self::check([['token' => 'OAI-SearchBot', 'state' => AiCrawlers::ALLOWED]]),
            botLogs: [],
        )), 'Without a server log there is nothing to compare the file against.');

        self::assertSame([], $rule->evaluate(new ProjectSignals(
            aiCrawlers: null,
            botLogs: [['bot' => 'openai', 'label' => 'OpenAI', 'forbidden' => 40, 'throttled' => 0, 'seen' => '2026-10-16 23:59:00']],
        )), 'Without a robots.txt check we cannot say the crawler was allowed.');

        self::assertSame([], $rule->evaluate(new ProjectSignals(
            aiCrawlers: self::check([['token' => 'GPTBot', 'state' => AiCrawlers::ALLOWED]]),
            botLogs: [['bot' => 'yandex', 'label' => 'Yandex', 'forbidden' => 40, 'throttled' => 0, 'seen' => '2026-10-16 23:59:00']],
        )), 'A bot the AI crawler check does not cover is not this rule’s business.');
    }

    /** @param list<array{token: string, state: string}> $agents */
    private static function check(array $agents): AiCrawlerCheck
    {
        $rows = [];
        foreach ($agents as $agent) {
            $rows[] = ['token' => $agent['token'], 'state' => $agent['state'], 'named' => true, 'blocked' => []];
        }

        return new AiCrawlerCheck(1, 'https://shop.test/robots.txt', AiCrawlers::ALLOWED, 200, $rows, AiCrawlers::ALLOWED, 200, 100, '2026-10-16 08:00:00');
    }
}
