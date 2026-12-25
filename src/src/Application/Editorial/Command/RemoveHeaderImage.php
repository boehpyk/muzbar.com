<?php

declare(strict_types=1);

namespace App\Application\Editorial\Command;

/** The intent "this article has no picture any more" (E-15). */
final readonly class RemoveHeaderImage
{
    public function __construct(
        public string $articleId,
    ) {
    }
}
