<?php

declare(strict_types=1);

namespace App\Application\Editorial\Command;

/** The intent "take this article off the site" (E-8). */
final readonly class UnpublishArticle
{
    public function __construct(
        public string $articleId,
    ) {
    }
}
