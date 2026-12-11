<?php

declare(strict_types=1);

namespace App\Domain\Listing\Exception;

/**
 * L-34/L-35: a coordinate that is not a decimal number in range, or half a pair. `coordinate()` names
 * the field the HTTP layer puts the message on. Fixed messages; the input — the seller's precise
 * pin — is never echoed. Twin of Directory's `InvalidGeoPoint` (copied, never imported).
 */
final class InvalidLocation extends \DomainException
{
    /** @param 'latitude'|'longitude' $coordinate */
    private function __construct(
        string $message,
        private readonly string $coordinate,
    ) {
        parent::__construct($message);
    }

    public static function latitude(): self
    {
        return new self('Enter a latitude between -90 and 90 in decimal degrees, e.g. 57.699124.', 'latitude');
    }

    public static function longitude(): self
    {
        return new self('Enter a longitude between -180 and 180 in decimal degrees, e.g. 11.947380.', 'longitude');
    }

    /** @param 'latitude'|'longitude' $blank the coordinate left empty */
    public static function incomplete(string $blank): self
    {
        return new self('Enter both latitude and longitude, or leave both empty.', $blank);
    }

    /** @return 'latitude'|'longitude' */
    public function coordinate(): string
    {
        return $this->coordinate;
    }
}
