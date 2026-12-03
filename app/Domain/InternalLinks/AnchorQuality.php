<?php

declare(strict_types=1);

namespace SeoControlCenter\Domain\InternalLinks;

/**
 * Whether an internal link's anchor text says anything (#31). "Click here" and
 * "read more" describe where the link sits, not what the target is about, and
 * an anchor that is just the URL tells a reader nothing they cannot see. Search
 * engines use the anchor as a description of the page it points at, so a page
 * linked only with words like these is linked without being described.
 *
 * The list is deliberately short and literal: a rule that guesses at meaning
 * would flag good anchors, and the audit reports the count, not a verdict on
 * the page.
 */
final class AnchorQuality
{
    /** Anchors that describe the click instead of the target. */
    public const array GENERIC = [
        'click here', 'click', 'here', 'this', 'this page', 'this link', 'this article', 'this post',
        'read more', 'read this', 'read on', 'learn more', 'find out more', 'more', 'see more', 'see details',
        'more info', 'more information', 'details', 'link', 'website', 'page', 'go', 'continue', 'continue reading',
        'view', 'view more', 'check it out', 'open', 'download', 'order now', 'buy now', 'shop now', 'start',
    ];
    /** Anchors shorter than this describe nothing on their own. */
    public const int MIN_LENGTH = 3;
    public const int MAX_LENGTH = 160;

    /**
     * @param string $targetUrl the page the link points at, to recognise an anchor that is only its address
     */
    public static function isWeak(?string $anchor, string $targetUrl = ''): bool
    {
        $text = trim(mb_strtolower((string) preg_replace('/\s+/u', ' ', (string) $anchor)));
        if ($text === '' || mb_strlen($text) < self::MIN_LENGTH || mb_strlen($text) > self::MAX_LENGTH) {
            return true;
        }
        if (in_array($text, self::GENERIC, true)) {
            return true;
        }
        // A bare URL, a path, or the target's own address as the anchor.
        if (preg_match('~^(https?://|www\.)~', $text) === 1 || str_starts_with($text, '/')) {
            return true;
        }
        if ($targetUrl !== '' && in_array($text, [strtolower(trim($targetUrl)), strtolower(rtrim((string) parse_url($targetUrl, PHP_URL_PATH), '/'))], true)) {
            return true;
        }

        return preg_match('~^[a-z0-9-]+(\.[a-z0-9-]+)+$~', $text) === 1;
    }

    /**
     * Anchors that are weak, grouped per label, most frequent first — the shape
     * the audit reports.
     *
     * @param list<array{anchor: ?string, url: string}> $links
     * @return list<array{anchor: string, count: int, targets: list<string>}>
     */
    public static function summarize(array $links): array
    {
        $groups = [];
        foreach ($links as $link) {
            if (!self::isWeak($link['anchor'], $link['url'])) {
                continue;
            }
            $label = trim(mb_strtolower((string) preg_replace('/\s+/u', ' ', (string) $link['anchor'])));
            $label = $label === '' ? '(no text)' : $label;
            $groups[$label] ??= ['anchor' => $label, 'count' => 0, 'targets' => []];
            ++$groups[$label]['count'];
            if (count($groups[$label]['targets']) < 5) {
                $groups[$label]['targets'][] = $link['url'];
            }
        }
        usort($groups, static fn(array $a, array $b): int => [$b['count'], $a['anchor']] <=> [$a['count'], $b['anchor']]);

        return $groups;
    }
}
