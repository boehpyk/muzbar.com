<?php

declare(strict_types=1);

namespace App\Infrastructure\Media;

/**
 * The owner of one directory of the media volume says which of its files are in use, so that the
 * sweep may delete the others (ADR-0046 decision 8). Every implementation is tagged by `_instanceof`
 * in `services.yaml`. A directory nobody claims is never swept.
 */
interface MediaReferences
{
    /** The directory given to `MediaStore`; claimed by one owner only. */
    public function directory(): string;

    /**
     * Every key a row names, whatever the row's status. Throws when it cannot tell: the sweep then
     * deletes nothing.
     *
     * @return list<string>
     */
    public function keysInUse(): array;
}
