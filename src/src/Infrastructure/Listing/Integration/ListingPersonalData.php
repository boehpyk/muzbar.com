<?php

declare(strict_types=1);

namespace App\Infrastructure\Listing\Integration;

use App\Domain\Identity\Port\PersonalDataHolder;
use App\Domain\Identity\Port\QueuedMail;
use App\Domain\Identity\ValueObject\UserId;
use App\Domain\Listing\Port\Categories;
use App\Domain\Listing\Port\PhotoFiles;
use App\Domain\Listing\ValueObject\Photos;
use App\Infrastructure\Listing\Persistence\Doctrine\Type\ListingPhotosType;
use Doctrine\DBAL\Connection;

/**
 * What Listing keeps about a person (ADR-0044): listings with their values, search text and
 * photos (rows and files), the seller profile, and every enquiry they are **either** party of — it is about both, so it goes with either.
 *
 * Set-based SQL and not `ListingRepository`: deletion bypasses no rule (ADR-0012 d.1). Inside
 * `holdSteady()` like every other write of a listing (ADR-0019 d.5).
 */
final readonly class ListingPersonalData implements PersonalDataHolder
{
    public function __construct(
        private Connection $connection,
        private Categories $categories,
        private QueuedMail $queuedMail,
        private PhotoFiles $files,
    ) {
    }

    public function eraseAllOf(UserId $person): void
    {
        $this->categories->holdSteady(function () use ($person): void {
            $p = ['person' => $person->toString()];

            // THE FILES BEFORE THE ROWS, against M-4 and on purpose (ADR-0047 decision 4). Only the row
            // names the files: with it gone first, a crash would leave a person's photos public until the
            // sweep, and a second run could not find them. This way the leftover is a broken picture on a
            // listing about to disappear, and running it again finishes. `FOR UPDATE`: a photo being
            // committed is waited for and seen; one after it finds no row and discards its own files.
            foreach ($this->connection->fetchFirstColumn('SELECT photos FROM listing_listing WHERE seller_id = :person FOR UPDATE', $p) as $stored) {
                /** @var Photos $photos */
                $photos = $this->connection->convertToPHPValue($stored, ListingPhotosType::NAME);
                $this->files->discard(...$photos->toList());
            }

            // Order: what is found through a row goes before that row (ADR-0044 d.3). The relay mail
            // holds text the person wrote and sits in somebody else's queue: only the enquiry id finds it.
            /** @var list<string> $enquiries */
            $enquiries = $this->connection->fetchFirstColumn('SELECT id FROM listing_enquiry WHERE seller_id = :person OR buyer_id = :person', $p);
            $this->queuedMail->discardMentioning(...$enquiries);
            $this->connection->executeStatement('DELETE FROM listing_enquiry WHERE seller_id = :person OR buyer_id = :person', $p);

            $this->connection->executeStatement('DELETE FROM listing_attribute_value WHERE listing_id IN (SELECT id FROM listing_listing WHERE seller_id = :person)', $p);
            $this->connection->executeStatement('DELETE FROM listing_seller_profile WHERE seller_id = :person', $p);
            // Search's text rows follow by their own ON DELETE CASCADE (ADR-0025).
            $this->connection->executeStatement('DELETE FROM listing_listing WHERE seller_id = :person', $p);
        });
    }
}
