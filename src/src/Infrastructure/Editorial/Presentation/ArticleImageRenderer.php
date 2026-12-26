<?php

declare(strict_types=1);

namespace App\Infrastructure\Editorial\Presentation;

use App\Infrastructure\Editorial\Media\BodyPictures;
use League\CommonMark\Extension\CommonMark\Node\Inline\HtmlInline;
use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Node\Inline\Newline;
use League\CommonMark\Node\Node;
use League\CommonMark\Node\StringContainerInterface;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;
use League\CommonMark\Util\HtmlElement;

/**
 * Renders `![alt](src)` as an `<img>` only when `src` is a stored body picture of ours; any other
 * image is its alt text, the children escaped by their own renderers (E-13). `src`, `width` and
 * `height` come from `BodyPictures`, never from the text, and a title is dropped. Registered by
 * `ArticleMarkdown` above core's image renderer.
 */
final readonly class ArticleImageRenderer implements NodeRendererInterface
{
    public function __construct(
        private BodyPictures $pictures,
    ) {
    }

    public function render(Node $node, ChildNodeRendererInterface $childRenderer): HtmlElement|string
    {
        if (!$node instanceof Image) {
            throw new \InvalidArgumentException('Renders images only.');
        }

        $picture = $this->pictures->find($node->getUrl());

        if (null === $picture) {
            return $childRenderer->renderNodes($node->children());
        }

        return new HtmlElement('img', [
            'src' => $picture['src'],
            'alt' => self::plainText($node),
            'width' => (string) $picture['width'],
            'height' => (string) $picture['height'],
            'loading' => 'lazy',
        ], '', true);
    }

    /** Not core's own alt text, which would print raw HTML that `html_input: 'strip'` removes elsewhere. */
    private static function plainText(Image $image): string
    {
        $text = '';

        foreach ($image->iterator() as $node) {
            $text .= match (true) {
                $node instanceof Newline => ' ',
                $node instanceof HtmlInline => '',
                $node instanceof StringContainerInterface => $node->getLiteral(),
                default => '',
            };
        }

        return $text;
    }
}
