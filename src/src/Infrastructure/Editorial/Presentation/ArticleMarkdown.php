<?php

declare(strict_types=1);

namespace App\Infrastructure\Editorial\Presentation;

use App\Infrastructure\Editorial\Media\BodyPictures;
use League\CommonMark\Environment\Environment;
use League\CommonMark\Extension\CommonMark\CommonMarkCoreExtension;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Extension\ExternalLink\ExternalLinkExtension;
use League\CommonMark\MarkdownConverter;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

/**
 * `article_markdown` — the one way an article's body becomes HTML, and **the only `is_safe` output
 * under `templates/editorial/`** (ADR-0041 decision 6, E-13). There is no port: nothing inside the
 * hexagon renders an article, so the rule "what HTML may reach a browser" is presentation's, and
 * `ArticleMarkdownTest` is its check.
 *
 * The configuration is the rule; each line is pinned by a mutation:
 * - CommonMark core only — no tables, autolinks, strikethrough or other syntax extensions;
 * - `html_input: 'strip'`, never `escape` or `allow` — raw HTML in the source vanishes (an admin
 *   pasting a `<script>` sees it gone in the preview, not printed as text);
 * - `allow_unsafe_links: false` — no `javascript:`, `vbscript:`, `data:` (bar images, which we drop) `href`;
 * - an image renders as its alt text unless it is a stored body picture of ours
 *   (`ArticleImageRenderer`, ADR-0046);
 * - `ExternalLinkExtension` adds **no syntax**: it only sets `rel="noopener"` on links whose host is
 *   not ours. No `nofollow`, no `noreferrer`, no `target`.
 *
 * `muzbar.com` is a literal, not `DEFAULT_URI`: articles are written for production.
 *
 * ponytail: rendered on every view, no cache. If a profile ever shows it on a hot path, cache the
 * HTML keyed by `(id, md5(text))`.
 */
final class ArticleMarkdown extends AbstractExtension
{
    private readonly MarkdownConverter $converter;

    public function __construct(BodyPictures $pictures)
    {
        $environment = new Environment([
            'html_input' => 'strip',
            'allow_unsafe_links' => false,
            'external_link' => [
                'internal_hosts' => ['muzbar.com'],
                'open_in_new_window' => false,
                'nofollow' => '',
                'noopener' => 'external',
                'noreferrer' => '',
            ],
        ]);
        $environment->addExtension(new CommonMarkCoreExtension());
        $environment->addExtension(new ExternalLinkExtension());
        // Above core's priority (0), so core's `<img>` renderer is never reached.
        $environment->addRenderer(Image::class, new ArticleImageRenderer($pictures), 10);

        $this->converter = new MarkdownConverter($environment);
    }

    public function getFilters(): array
    {
        return [
            new TwigFilter('article_markdown', $this->render(...), ['is_safe' => ['html']]),
        ];
    }

    public function render(string $markdown): string
    {
        return $this->converter->convert($markdown)->getContent();
    }
}
