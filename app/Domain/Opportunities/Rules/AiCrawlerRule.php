<?php

declare(strict_types=1);

namespace SeoControlCenter\Domain\Opportunities\Rules;

use SeoControlCenter\Domain\AiVisibility\AiCrawlers;
use SeoControlCenter\Domain\Opportunities\Opportunity;
use SeoControlCenter\Domain\Opportunities\OpportunityRule;
use SeoControlCenter\Domain\Opportunities\OpportunityType;
use SeoControlCenter\Domain\Opportunities\ProjectSignals;

/**
 * AI crawler access (0.43.0): robots.txt keeps search and answer crawlers
 * (ChatGPT search, Perplexity, Claude, Google, Bing, Apple) out of the home
 * page or of top Search Console pages, so their answers cannot show or cite
 * those pages. Training crawlers are the owner's choice and never a finding.
 */
final class AiCrawlerRule implements OpportunityRule
{
    public const string SUBJECT = 'crawler:ai_search';
    /** A crawler robots.txt allows but the server refuses (#33). */
    public const string SERVER_SUBJECT = 'crawler:ai_server_blocked';

    public function requires(?Opportunity $opportunity = null): array
    {
        return ['ai_crawlers'];
    }

    public function evaluate(ProjectSignals $signals): array
    {
        return [...$this->blockedByRobots($signals), ...$this->refusedByServer($signals)];
    }

    /**
     * robots.txt can allow a crawler while the web server, a CDN or a WAF refuses
     * it with 403 or 429. Google's own crawler apart, that is invisible everywhere
     * except the server log, so the bot-log import is what makes it visible (#33).
     *
     * @return list<Opportunity>
     */
    private function refusedByServer(ProjectSignals $signals): array
    {
        $check = $signals->aiCrawlers;
        if ($check === null || $signals->botLogs === []) {
            return [];
        }
        // Only a crawler that robots.txt lets in is a server-side problem: a blocked
        // one is already reported by the rule below.
        $allowed = [];
        foreach ($check->agents as $agent) {
            if ($agent['state'] !== AiCrawlers::BLOCKED) {
                $allowed[$agent['token']] = true;
            }
        }
        $found = [];
        foreach ($signals->botLogs as $row) {
            $tokens = self::tokensFor($row['bot']);
            $free = array_values(array_filter($tokens, static fn(string $token): bool => isset($allowed[$token])));
            if ($free === []) {
                continue;
            }
            $found[] = new Opportunity(
                OpportunityType::AiVisibility,
                self::SERVER_SUBJECT,
                sprintf('Your server refused %s', $row['label']),
                sprintf(
                    'robots.txt allows %s to fetch your pages, but the server answered %d request%s with 403 and %d with 429 in the imported log of %s. A crawler that is refused cannot read the page and cannot cite it, whatever robots.txt says. Check the WAF, bot-protection and rate-limit rules for that user agent and allow it, or narrow the rate limit.',
                    self::names($free),
                    $row['forbidden'],
                    $row['forbidden'] === 1 ? '' : 's',
                    $row['throttled'],
                    substr($row['seen'], 0, 10) !== '' ? 'the log ending ' . substr($row['seen'], 0, 10) : 'the last import',
                ),
                [
                    ['label' => 'Crawler', 'value' => $row['label'] . ' (' . $row['bot'] . ')'],
                    ['label' => '403 Forbidden', 'value' => Format::int($row['forbidden']) . ' requests'],
                    ['label' => '429 Too many requests', 'value' => Format::int($row['throttled']) . ' requests'],
                    ['label' => 'robots.txt', 'value' => 'Allows it (' . $check->robotsUrl . ')'],
                    ['label' => 'Log', 'value' => substr($row['seen'], 0, 10) !== '' ? 'newest import, last line ' . $row['seen'] : 'newest import'],
                ],
                $row['forbidden'] + $row['throttled'] >= 10 ? 55 : 35,
                0,
                Opportunity::EFFORT_LOW,
            );
        }

        return $found;
    }

    /**
     * The AI crawler tokens a bot-log key stands for.
     *
     * @return list<string>
     */
    private static function tokensFor(string $bot): array
    {
        return match ($bot) {
            'openai' => ['OAI-SearchBot', 'ChatGPT-User'],
            'claude' => ['Claude-SearchBot', 'Claude-User'],
            'perplexity' => ['PerplexityBot', 'Perplexity-User'],
            'googlebot' => ['Googlebot'],
            'bingbot' => ['Bingbot'],
            default => [],
        };
    }

    /** @return list<Opportunity> */
    private function blockedByRobots(ProjectSignals $signals): array
    {
        $check = $signals->aiCrawlers;
        $blocked = $check?->blockedSearch() ?? [];
        if ($check === null || $blocked === []) {
            return [];
        }
        $whole = array_values(array_filter($blocked, static fn(array $a): bool => $a['state'] === AiCrawlers::BLOCKED));
        $tokens = array_map(static fn(array $a): string => $a['token'], $blocked);
        $search = in_array('Googlebot', $tokens, true) || in_array('Bingbot', $tokens, true);
        $paths = array_values(array_unique(array_merge(...array_map(static fn(array $a): array => $a['blocked'], $blocked))));

        return [new Opportunity(
            OpportunityType::AiVisibility,
            self::SUBJECT,
            sprintf('robots.txt blocks %s', self::names($tokens)),
            sprintf(
                '%s%s. Pages a crawler may not fetch cannot be shown or cited in its answers. Allow these crawlers in robots.txt (a group naming them with "Allow: /", or remove the Disallow lines that match them), unless keeping them out is intended.',
                $whole !== [] ? 'robots.txt does not let ' . self::names(array_map(static fn(array $a): string => $a['token'], $whole)) . ' fetch your home page' : 'robots.txt keeps these crawlers out of some of your top Search Console pages',
                $whole !== [] && count($whole) < count($blocked) ? ', and keeps others out of some top pages' : '',
            ),
            [
                ['label' => 'Blocked crawlers', 'value' => implode(', ', array_map(static fn(array $a): string => $a['token'] . ($a['state'] === AiCrawlers::BLOCKED ? ' (whole site)' : ' (some top pages)'), $blocked))],
                ['label' => 'Top pages blocked', 'value' => $paths !== [] ? implode(', ', array_slice($paths, 0, 6)) . (count($paths) > 6 ? ' +' . (count($paths) - 6) : '') : '—'],
                ['label' => 'robots.txt', 'value' => $check->robotsUrl],
                ['label' => 'Checked', 'value' => substr($check->checkedAt, 0, 10)],
            ],
            $search ? 90 : ($whole !== [] ? 60 : 40),
            0,
            Opportunity::EFFORT_LOW,
        )];
    }

    /** @param list<string> $tokens */
    private static function names(array $tokens): string
    {
        return count($tokens) > 4 ? implode(', ', array_slice($tokens, 0, 4)) . ' and ' . (count($tokens) - 4) . ' more' : implode(', ', $tokens);
    }
}
