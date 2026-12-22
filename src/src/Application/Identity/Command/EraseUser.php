<?php

declare(strict_types=1);

namespace App\Application\Identity\Command;

/**
 * Delete an account and everything the person owns or wrote (ADR-0044). `$confirmation` is the
 * account's email as typed by whoever asks: this cannot be undone.
 */
final readonly class EraseUser
{
    public function __construct(
        public string $userId,
        public string $confirmation,
    ) {
    }
}
