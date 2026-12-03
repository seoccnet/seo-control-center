<?php

declare(strict_types=1);

namespace SeoControlCenter\Domain\InternalLinks;

/**
 * Internal link equity that leaves the site through followed external links in
 * the template (#31).
 *
 * A footer or menu link that repeats on many pages passes a share of every
 * page's strength to another site. That can be intentional — a sister site, a
 * payment provider — but it is worth naming, because a nofollow would keep the
 * equity here and a link in the text still reads the same to a visitor.
 *
 * Only links the crawler could place are counted: an audit crawled before the
 * region was recorded reads as unknown and is never reported.
 */
final class LinkEquity
{
    /** Pages a host must be linked from before the leak is worth naming. */
    public const int MIN_PAGES = 5;
    /** Template regions whose links repeat on every page. */
    public const array TEMPLATE_PLACES = ['nav', 'header', 'footer', 'aside'];

    /**
     * @param list<array{pageId: int, url: string, place: ?string, nofollow: bool}> $refs external links of the audit
     * @return list<array{host: string, pages: int}> hosts linked followed from a template region on many pages, widest first
     */
    public static function templateHosts(array $refs, int $minPages = self::MIN_PAGES): array
    {
        $hosts = [];
        foreach ($refs as $ref) {
            if ($ref['nofollow'] || !in_array($ref['place'] ?? '', self::TEMPLATE_PLACES, true)) {
                continue;
            }
            $host = self::host($ref['url']);
            if ($host === '') {
                continue;
            }
            $hosts[$host][$ref['pageId']] = true;
        }
        $found = [];
        foreach ($hosts as $host => $pages) {
            if (count($pages) >= $minPages) {
                $found[] = ['host' => $host, 'pages' => count($pages)];
            }
        }
        usort($found, static fn(array $a, array $b): int => [$b['pages'], $a['host']] <=> [$a['pages'], $b['host']]);

        return $found;
    }

    private static function host(string $url): string
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }
}
