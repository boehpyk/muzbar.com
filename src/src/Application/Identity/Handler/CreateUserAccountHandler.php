<?php

declare(strict_types=1);

namespace App\Application\Identity\Handler;

use App\Application\Identity\Command\CreateUserAccount;
use App\Domain\Identity\Entity\User;
use App\Domain\Identity\Exception\EmailAlreadyRegistered;
use App\Domain\Identity\Port\UserRepository;
use App\Domain\Identity\ValueObject\Email;
use App\Domain\Identity\ValueObject\UserId;
use App\Domain\Shared\Port\Clock;
use App\Domain\Shared\Port\DomainEventDispatcher;

/**
 * An admin creates an account from an email alone (ADR-0043, I-30): no credential, unverified.
 *
 * `RegisterUserHandler`'s shape without the password. `UserRegistered` is dispatched after the
 * save, so the existing listener queues the ordinary verification mail. `REGISTRATION_OPEN` is not
 * consulted on purpose — it guards the public form only.
 */
final readonly class CreateUserAccountHandler
{
    public function __construct(
        private UserRepository $users,
        private Clock $clock,
        private DomainEventDispatcher $events,
    ) {
    }

    /**
     * @throws \App\Domain\Identity\Exception\InvalidEmail
     * @throws EmailAlreadyRegistered
     */
    public function __invoke(CreateUserAccount $command): UserId
    {
        $email = Email::fromString($command->email);

        // Loses a race by design — the unique index is the guarantee (I-6), and the adapter
        // translates a lost race into this same exception. The pre-check makes the common case a
        // field error.
        if ($this->users->existsByEmail($email)) {
            throw EmailAlreadyRegistered::withEmail($email);
        }

        $user = User::registerByAdmin($this->users->nextIdentity(), $email, $this->clock->now());

        $this->users->save($user);
        $this->events->dispatch(...$user->releaseEvents());

        return $user->id();
    }
}
