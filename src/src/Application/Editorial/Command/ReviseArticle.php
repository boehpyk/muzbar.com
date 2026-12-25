<?php

declare(strict_types=1);

namespace App\Application\Editorial\Command;

/**
 * The intent "save this article" — and, with `$publish`, "Save and publish", in the same flush. A
 * revise replaces title, slug, lede, text and subjects at once. **No kind** (E-1: fixed at birth). No
 * defaults: `$publish` is the caller's to say, and a forgotten subject list would clear the stored one.
 */
final readonly class ReviseArticle
{
    /**
     * @param list<string> $brandIds the gear brands it is about
     * @param list<string> $modelIds the gear models it is about
     */
    public function __construct(
        public string $articleId,
        public string $title,
        public string $slug,
        public string $lede,
        public string $text,
        public array $brandIds,
        public array $modelIds,
        public bool $publish,
    ) {
    }
}
