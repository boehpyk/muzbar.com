<?php

declare(strict_types=1);

namespace App\Application\Listing\Command;

/**
 * The intent "this is how buyers reach me". `$sellerId` is the signed-in user (L-20 — never from the
 * request body). The raw field values travel as typed; blank means "no handle". No defaults: the
 * call replaces all four values, so a caller must say each one.
 */
final readonly class ChangeSellerContacts
{
    public function __construct(
        public string $sellerId,
        public string $phone,
        public bool $showPhone,
        public string $telegram,
        public bool $showTelegram,
    ) {
    }
}
