<?php

declare(strict_types=1);

namespace App\Tests\Unit\Infrastructure\Editorial;

use App\Infrastructure\Editorial\Media\BodyPictures;
use App\Infrastructure\Editorial\Presentation\ArticleMarkdown;
use App\Infrastructure\Media\MediaStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/**
 * E-13 (AC-22): what HTML an article's Markdown may produce. The extension's configuration is the
 * rule, so each case below is a mutation's catcher — (j) `html_input`, (k) `allow_unsafe_links`,
 * (l) the image renderer, (m) the `rel` options. No kernel: the extension builds its own converter.
 */
final class ArticleMarkdownTest extends TestCase
{
    private ArticleMarkdown $markdown;

    protected function setUp(): void
    {
        $this->markdown = new ArticleMarkdown(new BodyPictures(new MediaStore(sys_get_temp_dir().'/muzbar-no-pictures', new NullLogger())));
    }

    public function testAnHtmlBlockIsStrippedNotEscaped(): void
    {
        $html = $this->markdown->render("<script>alert(1)</script>\n\nAfter.");

        self::assertStringNotContainsString('<script', $html);
        self::assertStringNotContainsString('&lt;script', $html);
        self::assertStringNotContainsString('alert(1)', $html);
        self::assertStringContainsString('<p>After.</p>', $html);
    }

    public function testInlineHtmlIsStrippedAndItsTextKept(): void
    {
        self::assertSame("<p>Hi there</p>\n", $this->markdown->render('Hi <b onclick="x()">there</b>'));
    }

    #[DataProvider('embeds')]
    public function testNoImageOrFrameOrHandlerSurvives(string $source): void
    {
        $html = $this->markdown->render($source);

        self::assertStringNotContainsString('<img', $html);
        self::assertStringNotContainsString('<iframe', $html);
        self::assertStringNotContainsString('onerror', $html);
    }

    /** @return iterable<string, array{string}> */
    public static function embeds(): iterable
    {
        yield 'img block' => ['<img src=x onerror=alert(1)>'];
        yield 'img inline' => ['Look <img src=x onerror=alert(1)> here'];
        yield 'iframe' => ['<iframe src="https://evil.example"></iframe>'];
    }

    #[DataProvider('unsafeLinks')]
    public function testNoUnsafeSchemeReachesAnHref(string $source): void
    {
        $html = $this->markdown->render($source);

        // The link text may still read "javascript:…" (escaped, inert); no href may carry the scheme.
        self::assertDoesNotMatchRegularExpression('/href="[^"]*(javascript|vbscript|data):/i', $html);
        self::assertStringNotContainsStringIgnoringCase('href="javascript', $html);
    }

    /** @return iterable<string, array{string}> */
    public static function unsafeLinks(): iterable
    {
        yield 'javascript' => ['[x](javascript:alert(1))'];
        yield 'mixed case' => ['[x](JaVaScRiPt:alert(1))'];
        yield 'vbscript' => ['[x](vbscript:x)'];
        yield 'data' => ['[x](data:text/html,x)'];
        yield 'autolink' => ['<javascript:alert(1)>'];
    }

    public function testAnImageRendersAsItsAltText(): void
    {
        self::assertSame("<p>a cat</p>\n", $this->markdown->render('![a cat](https://example.com/cat.png)'));
    }

    public function testAnImagesAltTextIsEscaped(): void
    {
        $html = $this->markdown->render('![a <b>cat</b> & dog](https://example.com/cat.png)');

        self::assertStringNotContainsString('<img', $html);
        self::assertStringNotContainsString('<b>', $html);
        self::assertStringContainsString('&amp; dog', $html);
    }

    public function testAnExternalLinkCarriesExactlyNoopener(): void
    {
        // Exactly: no `nofollow`, no `noreferrer`, no `target` (mutation (m)).
        self::assertSame(
            '<p><a rel="noopener" href="https://www.openstreetmap.org/">OSM</a></p>'."\n",
            $this->markdown->render('[OSM](https://www.openstreetmap.org/)'),
        );
    }

    #[DataProvider('internalLinks')]
    public function testAnInternalLinkCarriesNoRel(string $source, string $expected): void
    {
        self::assertSame($expected, $this->markdown->render($source));
    }

    /** @return iterable<string, array{string, string}> */
    public static function internalLinks(): iterable
    {
        yield 'relative' => ['[browse](/browse)', '<p><a href="/browse">browse</a></p>'."\n"];
        yield 'absolute, ours' => ['[news](https://muzbar.com/news)', '<p><a href="https://muzbar.com/news">news</a></p>'."\n"];
    }

    public function testCoreMarkdownRenders(): void
    {
        $html = $this->markdown->render("## Opening day\n\nDoors open at **10:00**.\n\n```\n<b>bold</b>\n```");

        self::assertStringContainsString('<h2>Opening day</h2>', $html);
        self::assertStringContainsString('<strong>10:00</strong>', $html);
        self::assertStringContainsString('<pre><code>&lt;b&gt;bold&lt;/b&gt;', $html);
    }

    public function testNoSyntaxExtensionIsEnabled(): void
    {
        $html = $this->markdown->render("~~gone~~ https://example.com\n\n| a | b |\n|---|---|\n| 1 | 2 |");

        self::assertStringNotContainsString('<del>', $html);
        self::assertStringNotContainsString('<table>', $html);
        self::assertStringNotContainsString('<a ', $html);
    }

    public function testTheFilterIsTheOneSafeOutput(): void
    {
        $twig = new Environment(new ArrayLoader(['t' => '{{ body|article_markdown }}|{{ title }}']));
        $twig->addExtension($this->markdown);

        self::assertSame("<p><strong>b</strong></p>\n|&lt;b&gt;Title&lt;/b&gt;", $twig->render('t', ['body' => '**b**', 'title' => '<b>Title</b>']));
    }
}
