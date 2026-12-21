<?php

declare(strict_types=1);

namespace App\Domain\Directory\Exception;

/** D-9 / D-23: only a place that was published can be withdrawn or taken down — a draft was never public. Fixed messages, shown as is. */
final class ServiceProviderNotPublished extends \DomainException
{
    public static function cannotWithdraw(): self
    {
        return new self('This place is not published.');
    }

    public static function cannotTakeDown(): self
    {
        return new self('Only a place that was published can be taken down.');
    }
}
