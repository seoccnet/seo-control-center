<?php

declare(strict_types=1);

namespace SeoControlCenter\Tests\Unit\AiVisibility;

use PHPUnit\Framework\TestCase;
use SeoControlCenter\Domain\AiVisibility\CitationReadiness;

final class CitationReadinessDirectivesTest extends TestCase
{
    public function testSnippetBlockingDirectivesDetectsMetaAndHeaderDirectives(): void
    {
        self::assertSame([], CitationReadiness::snippetBlockingDirectives('index, follow', null));
        self::assertSame(['nosnippet', 'noai'], CitationReadiness::snippetBlockingDirectives('index, nosnippet', 'googlebot: noai'));
        self::assertSame(['max-snippet:0', 'noimageai'], CitationReadiness::snippetBlockingDirectives('max-snippet:0, noimageai', null));
        self::assertSame([], CitationReadiness::snippetBlockingDirectives('max-snippet:160', null));
    }
}
