<?php

declare(strict_types=1);

namespace App\Domain\Identity\Port;

use App\Domain\Identity\ValueObject\Email;

/**
 * Mail that is composed but not delivered yet, or that failed for good (ADR-0044 d.6). It holds
 * addresses and text people wrote, so erasure has to reach it. Other background messages wait in the same
 * queue, and `discardMentioning()` drops those too: they carry ids.
 */
interface QueuedMail
{
    /** Drops all mail naming exactly this address — as recipient or as `Reply-To`. */
    public function discardNaming(Email $address): void;

    /** Drops every message that mentions one of these UUIDs, e.g. in a link. No ids: does nothing. */
    public function discardMentioning(string ...$ids): void;
}
