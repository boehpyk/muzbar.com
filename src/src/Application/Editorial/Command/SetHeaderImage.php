<?php

declare(strict_types=1);

namespace App\Application\Editorial\Command;

/**
 * The intent "give this article this picture" — or, without a file, "describe the current one like
 * this".
 */
final readonly class SetHeaderImage
{
    /**
     * @param string|null $uploadedFile path of a local temporary file; null when none was chosen
     */
    public function __construct(
        public string $articleId,
        public ?string $uploadedFile,
        public string $altText,
    ) {
    }
}
