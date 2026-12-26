<?php

declare(strict_types=1);

namespace App\Infrastructure\Directory\Integration;

use App\Domain\Directory\Port\PhotoFiles;
use App\Domain\Directory\ValueObject\Photos;
use App\Domain\Identity\Port\PersonalDataHolder;
use App\Domain\Identity\ValueObject\UserId;
use App\Infrastructure\Directory\Persistence\Doctrine\Type\ServiceProviderPhotosType;
use Doctrine\DBAL\Connection;

/** What Directory keeps about a person (ADR-0044): their places, rooms inside the row, and the photos' files. */
final readonly class DirectoryPersonalData implements PersonalDataHolder
{
    public function __construct(
        private Connection $connection,
        private PhotoFiles $files,
    ) {
    }

    public function eraseAllOf(UserId $person): void
    {
        $this->connection->transactional(function () use ($person): void {
            $p = ['person' => $person->toString()];

            // THE FILES BEFORE THE ROWS, against M-4 and on purpose (ADR-0047 decision 4). Only the row
            // names the files: with it gone first, a crash would leave a person's photos public until the
            // sweep, and a second run could not find them. This way the leftover is a broken picture on a
            // place about to disappear, and running it again finishes. `FOR UPDATE`: a photo being
            // committed is waited for and seen. An upload that loaded the place before this and saves
            // after it matches no row: a conflict, and its files wait for the sweep (ADR-0044's residual).
            foreach ($this->connection->fetchFirstColumn('SELECT photos FROM directory_service_provider WHERE owner_id = :person FOR UPDATE', $p) as $stored) {
                /** @var Photos $photos */
                $photos = $this->connection->convertToPHPValue($stored, ServiceProviderPhotosType::NAME);
                $this->files->discard(...$photos->toList());
            }

            $this->connection->executeStatement('DELETE FROM directory_service_provider WHERE owner_id = :person', $p);
        });
    }
}
