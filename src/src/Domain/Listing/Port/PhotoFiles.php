<?php

declare(strict_types=1);

namespace App\Domain\Listing\Port;

use App\Domain\Listing\Exception\InvalidPhoto;
use App\Domain\Listing\ValueObject\Photo;

/**
 * The stored files of the listings' photos (ADR-0046, ADR-0047). Files and rows cannot commit together,
 * so the callers keep M-4: `keep()` before the write that names the photo, `discard()` after the commit
 * that stops naming it. An erasure is the one exception (ADR-0047 decision 4).
 */
interface PhotoFiles
{
    /**
     * Stores the picture under a new key; the uploaded file itself is not kept. Slow (it decodes the
     * picture), so never call it inside `Categories::holdSteady()`.
     *
     * @param string $uploadedFile path of a local temporary file
     *
     * @throws InvalidPhoto when the file is refused; nothing is stored then
     */
    public function keep(string $uploadedFile): Photo;

    /** Best effort and never throws: what is left behind is swept. */
    public function discard(Photo ...$photos): void;
}
