<?php

declare(strict_types=1);

namespace App\Application\Identity\Handler;

use App\Application\Identity\Command\EraseUser;
use App\Domain\Identity\Exception\AdminAccountNotErasable;
use App\Domain\Identity\Exception\ErasureNotConfirmed;
use App\Domain\Identity\Exception\InvalidEmail;
use App\Domain\Identity\Exception\UserNotFound;
use App\Domain\Identity\Port\PersonalDataHolder;
use App\Domain\Identity\Port\QueuedMail;
use App\Domain\Identity\Port\UserRepository;
use App\Domain\Identity\ValueObject\Email;
use App\Domain\Identity\ValueObject\UserId;

/**
 * THE ORDER IS THE DESIGN (ADR-0044 d.3–d.4). There is no transaction across contexts, so the account
 * row is the commit point and goes **last**: everything else is found through it — the holders by its
 * id, the queue by its id and address. A crash anywhere leaves an account with less data, and running
 * the erase again finishes. Account first would leave rows nobody can find.
 *
 * No event, no mail, no log line: a record of who was erased is data about them (ADR-0044 d.8).
 */
final readonly class EraseUserHandler
{
    /**
     * @param iterable<PersonalDataHolder> $holders
     */
    public function __construct(
        private UserRepository $users,
        private iterable $holders,
        private QueuedMail $queuedMail,
    ) {
    }

    /**
     * @throws UserNotFound
     * @throws AdminAccountNotErasable I-31
     * @throws ErasureNotConfirmed
     */
    public function __invoke(EraseUser $command): void
    {
        $id = UserId::fromString($command->userId);
        $user = $this->users->findById($id) ?? throw UserNotFound::withId($id);

        $user->assertErasable();
        if (!self::confirms($command->confirmation, $user->email())) {
            throw ErasureNotConfirmed::create();
        }

        foreach ($this->holders as $holder) {
            $holder->eraseAllOf($id);
        }
        $this->queuedMail->discardNaming($user->email());
        // Not only mail waits there: "match alerts for this listing" carries its seller's id.
        $this->queuedMail->discardMentioning($id->toString());
        $this->users->erase($user);
    }

    private static function confirms(string $typed, Email $email): bool
    {
        try {
            return Email::fromString($typed)->equals($email);
        } catch (InvalidEmail) {
            return false;
        }
    }
}
