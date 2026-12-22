<?php

declare(strict_types=1);

namespace App\Infrastructure\Directory\Integration;

use App\Domain\Identity\Port\PersonalDataHolder;
use App\Domain\Identity\ValueObject\UserId;
use Doctrine\DBAL\Connection;

/** What Directory keeps about a person (ADR-0044): their places, rooms inside the row. */
final readonly class DirectoryPersonalData implements PersonalDataHolder
{
    public function __construct(
        private Connection $connection,
    ) {
    }

    public function eraseAllOf(UserId $person): void
    {
        $this->connection->executeStatement('DELETE FROM directory_service_provider WHERE owner_id = :person', ['person' => $person->toString()]);
    }
}
