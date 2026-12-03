<?php

declare(strict_types=1);

namespace SeoControlCenter\Modules\SiteAudit\Crawler;

/**
 * Recognises paginated listings (?page=2, ?p=3, ?paged=4, /blog/page/2/,
 * /p/2/, …), so a long series does not use up the audit's page limit and its
 * pages, which normally share a title, count as one page in the duplicate
 * checks.
 */
final class Pagination
{
    /** Pages of one series that the crawl follows. */
    public const int MAX_PAGE = 10;
    private const array PAGE_PARAMS = ['page', 'p', 'paged', 'pg', 'pagenum'];
    private const array OFFSET_PARAMS = ['start', 'offset'];
    /**
     * Trailing pagination segments in the path, as WordPress, Hugo and Shopify
     * write them. "/p/2/" is only a page at the root: deeper "/products/p/12345"
     * is a product address, not a listing. A page number starts at 1, so
     * "/page/0/" is not a listing page either.
     */
    private const array PATH_PATTERNS = ['~^/p/([1-9]\d{0,8})/?$~', '~/(?:page)/([1-9]\d{0,8})/?$~'];

    /**
     * The page number when $url is a paginated address, otherwise null.
     */
    public static function pageNumber(string $url): ?int
    {
        foreach (self::query($url) as $name => $value) {
            if (in_array(strtolower((string) $name), self::PAGE_PARAMS, true) && is_string($value) && ctype_digit($value)) {
                return (int) $value;
            }
        }
        $path = parse_url($url, PHP_URL_PATH);

        return is_string($path) && $path !== '' ? self::pageFromPath($path) : null;
    }

    /**
     * Whether the crawl should follow a link to $url.
     */
    public static function follow(string $url): bool
    {
        $page = self::pageNumber($url);

        return $page === null || $page <= self::MAX_PAGE;
    }

    /**
     * $url without its page and offset parameters: the same for every page of a series.
     */
    public static function series(string $url): string
    {
        $query = self::query($url);
        $base = self::withoutPagePath(explode('?', $url, 2)[0]);
        if ($query === []) {
            return $base;
        }
        $kept = array_filter($query, static fn(mixed $v, int|string $k): bool => !in_array(strtolower((string) $k), [...self::PAGE_PARAMS, ...self::OFFSET_PARAMS], true), ARRAY_FILTER_USE_BOTH);

        return $kept === [] ? $base : $base . '?' . http_build_query($kept);
    }

    private static function pageFromPath(string $path): ?int
    {
        foreach (self::PATH_PATTERNS as $pattern) {
            if (preg_match($pattern, $path, $matched) === 1) {
                return (int) $matched[1];
            }
        }

        return null;
    }

    /** The address of page 1 of the same series, keeping its trailing slash. */
    private static function withoutPagePath(string $url): string
    {
        $path = parse_url($url, PHP_URL_PATH);
        if (!is_string($path) || $path === '' || self::pageFromPath($path) === null) {
            return $url;
        }
        $trailingSlash = str_ends_with($path, '/');
        $stripped = (string) preg_replace(self::PATH_PATTERNS, '', $path);
        $stripped = $stripped === '' ? '/' : ($trailingSlash ? rtrim($stripped, '/') . '/' : $stripped);

        return substr($url, 0, strlen($url) - strlen($path)) . $stripped;
    }

    /**
     * @return array<int|string, mixed>
     */
    private static function query(string $url): array
    {
        $query = parse_url($url, PHP_URL_QUERY);
        if (!is_string($query) || $query === '') {
            return [];
        }
        parse_str($query, $params);

        return $params;
    }
}
