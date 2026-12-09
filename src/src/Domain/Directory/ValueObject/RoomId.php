<?php

declare(strict_types=1);

namespace App\Domain\Directory\ValueObject;

use App\Domain\Directory\Exception\InvalidRoomId;
use App\Domain\Shared\ValueObject\UuidIdShape;

/**
 * The local identity of a `Room` inside its place (D-14; ADR-0037 decision 2), minted by the
 * repository's `nextRoomIdentity()`. Local, but a UUID: a JS-free edit page carries it across a
 * request, where a position would silently name another room once a tab removed one.
 *
 * The shape (format, no `generate()`, why a trait) is documented once, on {@see UuidIdShape}.
 */
final readonly class RoomId
{
    use UuidIdShape;

    private static function malformed(string $value): InvalidRoomId
    {
        return InvalidRoomId::malformed();
    }
}
