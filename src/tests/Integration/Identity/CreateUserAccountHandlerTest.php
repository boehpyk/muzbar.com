<?php

declare(strict_types=1);

namespace App\Tests\Integration\Identity;

use App\Application\Identity\Command\CreateUserAccount;
use App\Application\Identity\Handler\CreateUserAccountHandler;
use App\Domain\Identity\Event\UserRegistered;
use App\Domain\Identity\Exception\EmailAlreadyRegistered;
use App\Domain\Identity\Exception\InvalidEmail;
use App\Domain\Identity\Port\UserRepository;
use App\Domain\Identity\ValueObject\Email;
use App\Domain\Identity\ValueObject\Role;
use App\Domain\Shared\Event\DomainEvent;
use App\Domain\Shared\Port\DomainEventDispatcher;
use App\Tests\Fixture\FrozenClock;
use App\Tests\Fixture\SpyDomainEventDispatcher;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/** `CreateUserAccountHandler` against the real database: AC-4, AC-5 (handler layer). */
final class CreateUserAccountHandlerTest extends KernelTestCase
{
    private UserRepository $users;
    private Connection $db;
    private SpyDomainEventDispatcher $events;
    private CreateUserAccountHandler $handler;

    protected function setUp(): void
    {
        self::bootKernel();

        $users = self::getContainer()->get(UserRepository::class);
        self::assertInstanceOf(UserRepository::class, $users);
        $this->users = $users;
        $db = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $db);
        $this->db = $db;
        $this->events = new SpyDomainEventDispatcher();
        $this->handler = new CreateUserAccountHandler($this->users, $this->clock(), $this->events);
    }

    private function clock(): FrozenClock
    {
        return new FrozenClock(new \DateTimeImmutable('2026-12-21T12:00:00+00:00'));
    }

    public function testItPersistsACredentiallessUnverifiedMemberAndDispatchesUserRegistered(): void
    {
        $id = ($this->handler)(new CreateUserAccount('  Shop.Owner@Example.COM '));

        $user = $this->users->findById($id);
        self::assertNotNull($user);
        self::assertSame('shop.owner@example.com', $user->email()->toString());
        self::assertNull($user->passwordHash());
        self::assertSame([], $user->oauthIdentities());
        self::assertNull($user->emailVerifiedAt());
        self::assertSame([Role::User], $user->roles());
        self::assertEquals(new \DateTimeImmutable('2026-12-21T12:00:00+00:00'), $user->registeredAt());

        $dispatched = $this->events->dispatched();
        self::assertCount(1, $dispatched);
        self::assertInstanceOf(UserRegistered::class, $dispatched[0]);
        self::assertTrue($dispatched[0]->userId()->equals($id));
    }

    public function testTheRowIsSavedBeforeTheEventIsDispatched(): void
    {
        $spy = new class($this->db) implements DomainEventDispatcher {
            public ?int $rowsAtDispatch = null;

            public function __construct(private readonly Connection $db)
            {
            }

            public function dispatch(DomainEvent ...$events): void
            {
                $count = $this->db->fetchOne("SELECT COUNT(*) FROM identity_user WHERE email = 'order@example.com'");
                $this->rowsAtDispatch = \is_int($count) ? $count : null;
            }
        };

        (new CreateUserAccountHandler($this->users, $this->clock(), $spy))(new CreateUserAccount('order@example.com'));

        self::assertSame(1, $spy->rowsAtDispatch);
    }

    public function testAnEmailAlreadyHeldInAnotherCaseIsRefusedAndNothingIsDispatched(): void
    {
        ($this->handler)(new CreateUserAccount('taken@example.com'));
        $events = new SpyDomainEventDispatcher();

        try {
            (new CreateUserAccountHandler($this->users, $this->clock(), $events))(new CreateUserAccount(' TAKEN@example.com'));
            self::fail('Expected EmailAlreadyRegistered.');
        } catch (EmailAlreadyRegistered) {
        }

        self::assertSame([], $events->dispatched());
        self::assertSame(1, $this->db->fetchOne('SELECT COUNT(*) FROM identity_user'));
    }

    public function testALostRaceAtTheUniqueIndexIsTheSameRefusalAndDispatchesNothing(): void
    {
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        $em->getEventManager()->addEventListener([Events::onFlush], new class($this->db) {
            public function __construct(private readonly Connection $db)
            {
            }

            public function onFlush(): void
            {
                $this->db->executeStatement("INSERT INTO identity_user (id, email, roles, oauth_identities, registered_at) VALUES ('0193a000-0000-7000-8000-0000000000aa', 'raced@example.com', '[\"ROLE_USER\"]', '[]', now())");
            }
        });

        try {
            ($this->handler)(new CreateUserAccount('raced@example.com'));
            self::fail('Expected EmailAlreadyRegistered.');
        } catch (EmailAlreadyRegistered) {
        }

        self::assertSame([], $this->events->dispatched());
        self::assertSame(1, $this->db->fetchOne('SELECT COUNT(*) FROM identity_user'));
    }

    public function testAnInvalidEmailWritesAndDispatchesNothing(): void
    {
        try {
            ($this->handler)(new CreateUserAccount('not-an-email'));
            self::fail('Expected InvalidEmail.');
        } catch (InvalidEmail) {
        }

        self::assertSame([], $this->events->dispatched());
        self::assertFalse($this->users->existsByEmail(Email::fromString('still-nobody@example.com')));
        self::assertSame(0, $this->db->fetchOne('SELECT COUNT(*) FROM identity_user'));
    }
}
