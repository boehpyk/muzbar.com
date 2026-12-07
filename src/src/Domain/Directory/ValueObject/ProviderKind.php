<?php

declare(strict_types=1);

namespace App\Domain\Directory\ValueObject;

/**
 * What kind of place a service provider is (D-7): exactly one of three. A business that is also
 * another kind registers a second place (owner, Q6). The backing string is what the `varchar(16)`
 * `kind` column stores; `label()` is the UI's word for it, kept here rather than in Twig.
 */
enum ProviderKind: string
{
    case Studio = 'studio';
    case RehearsalSpace = 'rehearsal_space';
    case Shop = 'shop';

    public function label(): string
    {
        return match ($this) {
            self::Studio => 'Studio',
            self::RehearsalSpace => 'Rehearsal space',
            self::Shop => 'Shop',
        };
    }
}
