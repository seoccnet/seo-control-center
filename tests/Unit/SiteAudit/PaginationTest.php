<?php

declare(strict_types=1);

namespace SeoControlCenter\Tests\Unit\SiteAudit;

use PHPUnit\Framework\TestCase;
use SeoControlCenter\Modules\SiteAudit\Crawler\Pagination;

final class PaginationTest extends TestCase
{
    public function testRecognisesPageNumbers(): void
    {
        self::assertSame(3, Pagination::pageNumber('https://shop.test/list?page=3'));
        self::assertSame(2, Pagination::pageNumber('https://shop.test/list?sort=new&paged=2'));
        self::assertNull(Pagination::pageNumber('https://shop.test/list?page=all'));
        self::assertNull(Pagination::pageNumber('https://shop.test/list'));
    }

    public function testFollowsOnlyTheFirstPagesOfASeries(): void
    {
        self::assertTrue(Pagination::follow('https://shop.test/list'));
        self::assertTrue(Pagination::follow('https://shop.test/list?page=10'));
        self::assertFalse(Pagination::follow('https://shop.test/list?page=11'));
    }

    public function testSeriesDropsPageAndOffsetParameters(): void
    {
        self::assertSame('https://shop.test/list', Pagination::series('https://shop.test/list?page=7'));
        self::assertSame('https://shop.test/list?sort=new', Pagination::series('https://shop.test/list?sort=new&p=2&offset=40'));
        self::assertSame('https://shop.test/list?type=herb', Pagination::series('https://shop.test/list?type=herb'));
    }

    /** #21: WordPress and Hugo write pages in the path, which the crawler now recognises. */
    public function testRecognisesPathBasedPagination(): void
    {
        self::assertSame(3, Pagination::pageNumber('https://shop.test/page/3/'));
        self::assertSame(2, Pagination::pageNumber('https://shop.test/blog/page/2/'));
        self::assertSame(4, Pagination::pageNumber('https://shop.test/category/news/page/4'));
        self::assertSame(2, Pagination::pageNumber('https://shop.test/p/2/'));
        self::assertSame(7, Pagination::pageNumber('https://shop.test/blog/page/7/?sort=new'));
        self::assertNull(Pagination::pageNumber('https://shop.test/pages/about'), '/pages/ is not a page.');
        self::assertNull(Pagination::pageNumber('https://shop.test/products/p/12345'), 'A product address is not a listing.');
        self::assertNull(Pagination::pageNumber('https://shop.test/blog/page/two'));
        self::assertNull(Pagination::pageNumber('https://shop.test/page/0/'), 'Page numbers start at 1.');
        self::assertNull(Pagination::pageNumber('https://shop.test/blog/page/0'));
        self::assertNull(Pagination::pageNumber('https://shop.test/p/0/'));
        self::assertTrue(Pagination::follow('https://shop.test/blog/page/10/'));
        self::assertFalse(Pagination::follow('https://shop.test/blog/page/11/'));
    }

    public function testPathPaginationCollapsesToOneSeries(): void
    {
        self::assertSame('https://shop.test/blog/', Pagination::series('https://shop.test/blog/page/2/'));
        self::assertSame('https://shop.test/blog', Pagination::series('https://shop.test/blog/page/2'));
        self::assertSame('https://shop.test/', Pagination::series('https://shop.test/page/3/'));
        self::assertSame('https://shop.test/', Pagination::series('https://shop.test/p/2/'));
        self::assertSame('https://shop.test/blog/?sort=new', Pagination::series('https://shop.test/blog/page/2/?sort=new'));
        self::assertSame('https://shop.test/products/p/12345', Pagination::series('https://shop.test/products/p/12345'), 'A product address keeps its path.');
        self::assertSame('https://shop.test/blog/', Pagination::series('https://shop.test/blog/'), 'Page 1 is unchanged.');
    }
}
