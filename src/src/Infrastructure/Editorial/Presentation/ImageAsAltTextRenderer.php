<?php

declare(strict_types=1);

namespace App\Infrastructure\Editorial\Presentation;

use League\CommonMark\Extension\CommonMark\Node\Inline\Image;
use League\CommonMark\Node\Node;
use League\CommonMark\Renderer\ChildNodeRendererInterface;
use League\CommonMark\Renderer\NodeRendererInterface;

/**
 * Renders `![alt](src)` as its alt text — the children, escaped by their own renderers — so no
 * `<img>` can come out of an article (E-13; its one picture is the header image). Registered by
 * `ArticleMarkdown` above core's image renderer.
 */
final class ImageAsAltTextRenderer implements NodeRendererInterface
{
    public function render(Node $node, ChildNodeRendererInterface $childRenderer): string
    {
        Image::assertInstanceOf($node);

        return $childRenderer->renderNodes($node->children());
    }
}
