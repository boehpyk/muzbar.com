<?php

declare(strict_types=1);

namespace App\Domain\Directory\Exception;

/**
 * D-6: a coordinate that is not a decimal number in range. `coordinate()` names the field the HTTP
 * layer puts the message on. Fixed messages, shown as they are; the input is never echoed.
 */
final class InvalidGeoPoint extends \DomainException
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

    /** @return 'latitude'|'longitude' */
    public function coordinate(): string
    {
        return $this->coordinate;
    }
}
