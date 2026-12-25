<?php

declare(strict_types=1);

namespace App\Domain\Editorial\Port;

use App\Domain\Editorial\Exception\InvalidHeaderImage;
use App\Domain\Editorial\ValueObject\AltText;
use App\Domain\Editorial\ValueObject\HeaderImage;

/**
 * The stored files of the articles' header images (ADR-0046). Files and rows cannot commit together,
 * so the callers keep M-4: `keep()` before the save that names the image, `discard()` after the save
 * that stops naming it.
 */
interface HeaderImages
{
    /**
     * Stores the picture under a new key; the uploaded file itself is not kept.
     *
     * @param string $uploadedFile path of a local temporary file
     *
     * @throws InvalidHeaderImage when the file is refused; nothing is stored then
     */
    public function keep(string $uploadedFile, AltText $alt): HeaderImage;

    /** Best effort and never throws: what is left behind is swept. */
    public function discard(HeaderImage $image): void;
}
