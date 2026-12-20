<?php

declare(strict_types=1);

namespace App\Application\Editorial\Command;

/**
 * The intent "save this article" — and, with `$publish`, "Save and publish", in the same flush. A
 * revise replaces title, slug, lede and text at once. **No kind** (E-1: fixed at birth). No
 * defaults: `$publish` is the caller's to say.
 */
final readonly class ReviseArticle
{
    public function __construct(
        public string $articleId,
        public string $title,
        public string $slug,
        public string $lede,
        public string $text,
        public bool $publish,
    ) {
    }
}
