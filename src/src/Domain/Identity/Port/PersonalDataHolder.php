<?php

declare(strict_types=1);

namespace App\Domain\Identity\Port;

use App\Domain\Identity\ValueObject\UserId;

/**
 * Somebody who keeps rows about a person outside Identity (ADR-0044 d.1). One implementation per
 * holding context, in **that context's** Infrastructure, so Identity never learns a foreign table name.
 *
 * A port and not an event: every holder must have succeeded before the account row may go, because the
 * account is what everything else is found through. That is a call list, and a port says so.
 */
interface PersonalDataHolder
{
    /** Deletes every row this context keeps about the person. Idempotent: a retry is the recovery. */
    public function eraseAllOf(UserId $person): void;
}
