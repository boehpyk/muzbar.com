<?php

declare(strict_types=1);

namespace App\Domain\Directory\Port;

use App\Domain\Directory\Exception\InvalidPhoto;
use App\Domain\Directory\ValueObject\Photo;

/**
 * The stored files of the places' photos (ADR-0046). Files and rows cannot commit together, so the
 * callers keep M-4: `keep()` before the save that names the photo, `discard()` after the save that stops
 * naming it. An erasure is the one exception (ADR-0047 decision 4).
 *
 * **Copied, not shared** — its twin is Listing's `PhotoFiles` (ADR-0036 decision 1).
 */
interface PhotoFiles
{
    /**
     * Stores the picture under a new key; the uploaded file itself is not kept. Slow (it decodes the
     * picture), so call it **before** loading the place: any save that lands between a load and its
     * save is a conflict (D-13).
     *
     * @param string $uploadedFile path of a local temporary file
     *
     * @throws InvalidPhoto when the file is refused; nothing is stored then
     */
    public function keep(string $uploadedFile): Photo;

    /** Best effort and never throws: what is left behind is swept. */
    public function discard(Photo ...$photos): void;
}
