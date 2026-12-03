<?php

declare(strict_types=1);

namespace SeoControlCenter\Tests\Unit\InternalLinks;

use PHPUnit\Framework\TestCase;
use SeoControlCenter\Domain\InternalLinks\LinkEquity;
use SeoControlCenter\Modules\SiteAudit\Crawler\HtmlPage;

/** Link equity (#31): a followed footer link passes strength out on every page. */
final class LinkEquityTest extends TestCase
{
    public function testOnlyFollowedTemplateLinksCount(): void
    {
        $refs = [];
        for ($page = 1; $page <= 6; ++$page) {
            $refs[] = ['pageId' => $page, 'url' => 'https://partner.test/', 'place' => 'footer', 'nofollow' => false];
            $refs[] = ['pageId' => $page, 'url' => 'https://nofollowed.test/', 'place' => 'footer', 'nofollow' => true];
            $refs[] = ['pageId' => $page, 'url' => 'https://cited.test/source', 'place' => 'body', 'nofollow' => false];
        }
        self::assertSame([['host' => 'partner.test', 'pages' => 6]], LinkEquity::templateHosts($refs), 'A nofollowed footer link and a citation in the text are not leakage.');
    }

    public function testAHostMustRepeatOnEnoughPages(): void
    {
        $refs = [];
        for ($page = 1; $page <= 4; ++$page) {
            $refs[] = ['pageId' => $page, 'url' => 'https://www.partner.test/', 'place' => 'nav', 'nofollow' => false];
        }
        self::assertSame([], LinkEquity::templateHosts($refs), 'Four pages are below the threshold.');

        $refs[] = ['pageId' => 5, 'url' => 'https://partner.test/pricing', 'place' => 'header', 'nofollow' => false];
        self::assertSame([['host' => 'partner.test', 'pages' => 5]], LinkEquity::templateHosts($refs), 'The same host on five pages, with "www." and paths folded together.');

        self::assertSame([], LinkEquity::templateHosts([['pageId' => 1, 'url' => 'https://partner.test/', 'place' => null, 'nofollow' => false]]), 'An audit without a recorded region never claims a leak.');
    }

    public function testTheCrawlerKeepsWhereAnExternalLinkSits(): void
    {
        $page = HtmlPage::parse('<html><body><nav><a href="https://partner.test/">Partner</a></nav><p>As <a href="https://cited.test/x" rel="nofollow">cited</a> shows.</p></body></html>', 'https://shop.test/');

        self::assertSame(['place' => 'nav', 'nofollow' => false], $page->externalLinkInfo['https://partner.test/']);
        self::assertTrue($page->externalLinkInfo['https://cited.test/x']['nofollow'], 'rel="nofollow" is recorded for external links too.');
        self::assertArrayNotHasKey('https://shop.test/', $page->externalLinkInfo, 'Internal links are not external.');
    }
}
