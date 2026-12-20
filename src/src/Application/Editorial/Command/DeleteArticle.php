<?php

declare(strict_types=1);

namespace App\Application\Editorial\Command;

/** The intent "throw this draft away" (E-11). */
final readonly class DeleteArticle
{
    public function __construct(
        public string $articleId,
    ) {
    }
}
