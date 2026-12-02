<?php

declare(strict_types=1);

namespace App\Application\Listing\Command;

/**
 * The intent "remind the sellers whose listings expire soon" (L-32, ADR-0032). The system is the
 * actor, so there is no seller id. `$limit` has no default: the caller says how many per run.
 */
final readonly class SendRenewalReminders
{
    public function __construct(
        public int $limit,
    ) {
    }
}
