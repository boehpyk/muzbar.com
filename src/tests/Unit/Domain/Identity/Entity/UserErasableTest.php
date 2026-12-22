<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Identity\Entity;

use App\Domain\Identity\Entity\User;
use App\Domain\Identity\Exception\AdminAccountNotErasable;
use App\Domain\Identity\ValueObject\Email;
use App\Domain\Identity\ValueObject\Role;
use App\Domain\Identity\ValueObject\UserId;
use PHPUnit\Framework\TestCase;

/** identity-erasure I-31. */
final class UserErasableTest extends TestCase
{
    public function testOnlyAnAccountHoldingTheAdminRoleIsRefused(): void
    {
        $user = User::registerByAdmin(UserId::fromString('0193a000-0000-7000-8000-000000000001'), Email::fromString('ann@example.com'), new \DateTimeImmutable('2026-12-22T10:00:00Z'));
        $user->assertErasable();

        $user->grantRole(Role::Admin);
        try {
            $user->assertErasable();
            self::fail('An admin account was erasable.');
        } catch (AdminAccountNotErasable $e) {
            self::assertSame('An admin account cannot be deleted here. Revoke the role on the console first.', $e->getMessage());
        }

        $user->revokeRole(Role::Admin);
        $user->assertErasable();
    }
}
