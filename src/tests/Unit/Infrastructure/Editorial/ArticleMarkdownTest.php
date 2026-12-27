<?php

declare(strict_types=1);

namespace App\Tests\Unit\Infrastructure\Editorial;

use App\Domain\Editorial\ValueObject\AltText;
use App\Infrastructure\Editorial\Media\BodyPictures;
use App\Infrastructure\Editorial\Presentation\ArticleMarkdown;
use App\Infrastructure\Media\MediaStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Symfony\Component\DomCrawler\Crawler;
use Twig\Environment;
use Twig\Loader\ArrayLoader;

/**
 * E-13 (AC-22): what HTML an article's Markdown may produce. The extension's configuration is the
 * rule, so each case below is a mutation's catcher — (j) `html_input`, (k) `allow_unsafe_links`,
 * (l) the image renderer, (m) the `rel` options. No kernel: the extension builds its own converter.
 *
 * article-body-images AC-1 … AC-5 and AC-7: the one `<img>` a text may produce, over real files in a
 * temporary directory. Wherever a URL is refused, a real picture lies at the good key, so the refusal
 * is by the URL's shape and not for want of a file.
 */
final class ArticleMarkdownTest extends TestCase
{
    /** Has letters, so the upper-case and percent-encoded spellings differ from it. */
    private const string KEY = 'abcdef0123456789abcdef0123456789';
    private const string URL = '/media/article-body/'.self::KEY.'-large.webp';
    private const string IMG = '<img src="'.self::URL.'" alt="%s" width="120" height="80" loading="lazy" />';

    private ArticleMarkdown $markdown;
    private string $mediaDir;

    protected function setUp(): void
    {
        $this->mediaDir = sys_get_temp_dir().'/muzbar-body-pictures-'.bin2hex(random_bytes(6));
        mkdir($this->mediaDir);
        $this->markdown = new ArticleMarkdown(new BodyPictures(new MediaStore($this->mediaDir, new NullLogger())));
    }

    protected function tearDown(): void
    {
        foreach ((array) glob($this->mediaDir.'/*/*') as $file) {
            unlink((string) $file);
        }
        foreach ((array) glob($this->mediaDir.'/*') as $directory) {
            rmdir((string) $directory);
        }
        rmdir($this->mediaDir);
    }

    /** A real 120×80 WebP under the media directory. */
    private function picture(string $directory = 'article-body', string $name = self::KEY.'-large.webp'): string
    {
        $path = $this->mediaDir.'/'.$directory;
        if (!is_dir($path)) {
            mkdir($path);
        }
        $image = imagecreatetruecolor(120, 80);
        self::assertNotFalse($image);
        self::assertTrue(imagewebp($image, $path.'/'.$name));

        return $path.'/'.$name;
    }

    public function testOurBodyPictureRendersWithItsSizeReadFromTheFile(): void
    {
        $this->picture();

        self::assertSame('<p>'.\sprintf(self::IMG, 'A red guitar')."</p>\n", $this->markdown->render('![A red guitar]('.self::URL.')'));
    }

    #[DataProvider('foreignUrls')]
    public function testAnyOtherUrlRendersAsItsAltText(string $url): void
    {
        $this->picture();
        $this->picture(name: self::KEY.'-thumb.webp');
        $this->picture('articles');
        $this->picture('listings');
        // Files at the near-miss keys too: a looser pattern must not be saved by a missing file.
        foreach ([substr(self::KEY, 1), self::KEY.'a', strtoupper(self::KEY)] as $key) {
            $this->picture(name: $key.'-large.webp');
        }

        self::assertSame("<p>A red guitar</p>\n", $this->markdown->render('![A red guitar]('.$url.')'));
    }

    /** @return iterable<string, array{string}> */
    public static function foreignUrls(): iterable
    {
        $key = self::KEY;
        $url = self::URL;

        yield 'another site' => ['https://evil.example'.$url];
        yield 'our own site, absolute' => ['https://muzbar.com'.$url];
        yield 'protocol-relative' => ['//muzbar.com'.$url];
        yield 'relative, no leading slash' => [ltrim($url, '/')];
        yield 'a header image' => ['/media/articles/'.$key.'-large.webp'];
        yield 'a listing photo' => ['/media/listings/'.$key.'-large.webp'];
        yield 'the thumbnail' => ['/media/article-body/'.$key.'-thumb.webp'];
        yield 'a query string' => [$url.'?v=1'];
        yield 'an empty query string' => [$url.'?'];
        yield 'a fragment' => [$url.'#top'];
        yield 'an empty fragment' => [$url.'#'];
        yield 'a longer extension' => [$url.'.png'];
        yield 'a trailing slash' => [$url.'/'];
        yield 'a trailing space' => ['<'.$url.' >'];
        yield 'a doubled slash' => ['/media//article-body/'.$key.'-large.webp'];
        yield '../ back into the directory' => ['/media/article-body/../article-body/'.$key.'-large.webp'];
        yield '../ from another directory' => ['/media/listings/../article-body/'.$key.'-large.webp'];
        yield './ in the path' => ['/media/article-body/./'.$key.'-large.webp'];
        yield 'a key of 31 characters' => ['/media/article-body/'.substr($key, 1).'-large.webp'];
        yield 'a key of 33 characters' => ['/media/article-body/'.$key.'a-large.webp'];
        yield 'an upper-case key' => ['/media/article-body/'.strtoupper($key).'-large.webp'];
        yield 'an upper-case path' => ['/MEDIA/article-body/'.$key.'-large.webp'];
        yield 'an upper-case extension' => ['/media/article-body/'.$key.'-large.WEBP'];
        yield 'a percent-encoded letter of the key' => ['/media/article-body/%61'.substr($key, 1).'-large.webp'];
        yield 'a percent-encoded slash' => ['/media/article-body%2F'.$key.'-large.webp'];
        yield 'a percent-encoded hyphen' => ['/media/article-body/'.$key.'%2Dlarge.webp'];
        yield 'javascript:' => ['javascript:alert(1)'];
        yield 'javascript: before the path' => ['javascript:'.$url];
        yield 'a data: URL' => ['data:image/png;base64,iVBORw0KGgo='];
        yield 'data: before the path' => ['data:'.$url];
    }

    #[DataProvider('brokenFiles')]
    public function testARightUrlWithoutAReadablePictureRendersAsItsAltText(?string $contents): void
    {
        if (null !== $contents) {
            file_put_contents($this->picture(), $contents);
        }

        self::assertSame("<p>A red guitar</p>\n", $this->markdown->render('![A red guitar]('.self::URL.')'));
    }

    /** @return iterable<string, array{string|null}> */
    public static function brokenFiles(): iterable
    {
        yield 'missing' => [null];
        yield 'empty' => [''];
        yield 'not an image' => ['just words'];
    }

    #[DataProvider('altTexts')]
    public function testTheAltTextIsPlainEscapedText(string $source, string $alt): void
    {
        $this->picture();

        self::assertSame('<p>'.\sprintf(self::IMG, $alt)."</p>\n", $this->markdown->render(\sprintf($source, self::URL)));
    }

    /** @return iterable<string, array{string, string}> source with `%s` for the URL, expected attribute */
    public static function altTexts(): iterable
    {
        yield 'none' => ['![](%s)', ''];
        yield 'Markdown is read as text' => ['![a *b*](%s)', 'a b'];
        yield 'raw HTML vanishes' => ['![a <b>c</b>](%s)', 'a c'];
        yield 'quote, ampersand and less-than are escaped' => ['![a "q" & 1 < 2](%s)', 'a &quot;q&quot; &amp; 1 &lt; 2'];
        yield 'a title is dropped' => ['![a](%s "t")', 'a'];
    }

    #[DataProvider('descriptions')]
    public function testTheSnippetGivesOnePictureDescribedExactlyAsTyped(string $description): void
    {
        $this->picture();
        $alt = AltText::fromString($description);

        $html = $this->markdown->render('Before. '.BodyPictures::markdown(self::URL, $alt).' After.');

        $page = new Crawler($html);
        self::assertCount(1, $page->filter('img'), $html);
        self::assertSame($description, $page->filter('img')->attr('alt'), $html);
        self::assertSame(self::URL, $page->filter('img')->attr('src'));
        // Nothing of the description leaked into the text around the picture.
        self::assertSame('Before.  After.', $page->filter('p')->text(normalizeWhitespace: false), $html);
        self::assertCount(1, $page->filter('p'));
        self::assertCount(0, $page->filter('a, b, em, strong, code, script'), $html);
    }

    /** @return iterable<string, array{string}> */
    public static function descriptions(): iterable
    {
        foreach ([
            'back\\slash', 'ends in a backslash\\', 'two \\\\ of them', 'a [square] bracket', 'unbalanced ] then [',
            'round (brackets) and )(', '*stars* and **more**', '_under_ __scores__', 'one ` backtick', '``two``',
            '1 < 2 > 0', 'R&D', 'wow! !', '![not a picture](x)', 'say "hi"', '&amp;', '&copy; &#97;', '<b>bold</b>',
            '<script>alert(1)</script>', '<https://example.com>', '<a@example.com>', 'a](javascript:alert(1))',
            '~tilde~ # | Гітара €',
        ] as $description) {
            yield $description => [$description];
        }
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
