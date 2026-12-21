<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Identity\Entity;

use App\Domain\Identity\Entity\User;
use App\Domain\Identity\Event\UserRegistered;
use App\Domain\Identity\ValueObject\Email;
use App\Domain\Identity\ValueObject\HashedPassword;
use App\Domain\Identity\ValueObject\Role;
use App\Domain\Identity\ValueObject\UserId;
use PHPUnit\Framework\TestCase;

/** I-30 (ADR-0043): an admin-created account holds no credential and is unverified at birth. */
final class UserRegisterByAdminTest extends TestCase
{
    private const string ID = '018f5b2a-0000-7000-8000-000000000000';
    private const string EMAIL = 'shop@example.com';

    private \DateTimeImmutable $registeredAt;

    protected function setUp(): void
    {
        $this->registeredAt = new \DateTimeImmutable('2026-12-21T10:00:00+00:00');
    }

    public function testAnAdminCreatedAccountHoldsNoPasswordAndNoIdentity(): void
    {
        $user = $this->created();

        self::assertNull($user->passwordHash());
        self::assertSame([], $user->oauthIdentities());
        self::assertNull($user->passwordChangedAt());
    }

    public function testItIsUnverifiedAndNotUsableWithOnlyTheBaseRole(): void
    {
        $user = $this->created();

        self::assertNull($user->emailVerifiedAt());
        self::assertFalse($user->isUsable());
        self::assertSame([Role::User], $user->roles());
        self::assertSame($this->registeredAt, $user->registeredAt());
    }

    public function testItRecordsExactlyUserRegistered(): void
    {
        $events = $this->created()->releaseEvents();

        self::assertCount(1, $events);
        self::assertInstanceOf(UserRegistered::class, $events[0]);
        self::assertSame(self::ID, $events[0]->userId()->toString());
        self::assertSame(self::EMAIL, $events[0]->email()->toString());
        self::assertSame($this->registeredAt, $events[0]->occurredAt());
    }

    public function testAPasswordAndAVerificationMakeItUsable(): void
    {
        $user = $this->created();

        $user->changePassword(HashedPassword::fromString('chosen-by-the-person'), $this->registeredAt->modify('+1 day'));
        $user->verifyEmail($this->registeredAt->modify('+1 day'));

        self::assertTrue($user->hasPassword());
        self::assertTrue($user->isUsable());
    }

    private function created(): User
    {
        return User::registerByAdmin(UserId::fromString(self::ID), Email::fromString(self::EMAIL), $this->registeredAt);
    }
}
