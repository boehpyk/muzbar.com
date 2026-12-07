<?php

declare(strict_types=1);

namespace App\Domain\Directory\Exception;

/** D-9: only a published place can be withdrawn — a draft was never public. Fixed message, shown as is. */
final class ServiceProviderNotPublished extends \DomainException
{
    public static function cannotWithdraw(): self
    {
        return new self('This place is not published.');
    }
}
