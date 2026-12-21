<?php

declare(strict_types=1);

namespace App\Tests\Integration\Identity;

use App\Domain\Identity\ValueObject\Email;
use App\Domain\Identity\ValueObject\UserId;
use App\Infrastructure\Identity\Persistence\Doctrine\DbalUsers;
use App\Tests\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/** The admin's read model: AC-2 (escaping, order, total, pages) and AC-3 (booleans, never values). */
final class DbalUsersTest extends KernelTestCase
{
    private DbalUsers $users;

    protected function setUp(): void
    {
        self::bootKernel();
        $db = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $db);
        $this->users = new DbalUsers($db);
    }

    private function user(string $email, int $n): void
    {
        UserFactory::createOne([
            'id' => UserId::fromString(\sprintf('0193a000-0000-7000-8000-%012d', $n)),
            'email' => Email::fromString($email),
        ]);
    }

    /** @return list<string> */
    private function emails(?string $q, int $page = 1): array
    {
        return array_column($this->users->page($q, $page)['users'], 'email');
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function searches(): iterable
    {
        yield 'percent is literal' => ['%', ['a%b@example.com']];
        yield 'underscore is literal' => ['_', ['a_b@example.com']];
        yield 'backslash is literal' => ['\\', []];
        yield 'substring, any case' => ['PLAIN', ['plain@example.com']];
        yield 'no match' => ['zzz', []];
    }

    /** @param list<string> $expected */
    #[DataProvider('searches')]
    public function testSearchIsALiteralCaseInsensitiveSubstring(string $q, array $expected): void
    {
        $this->user('plain@example.com', 1);
        $this->user('a_b@example.com', 2);
        $this->user('a%b@example.com', 3);

        self::assertSame($expected, $this->emails($q));
    }

    public function testNewestFirstTwentyPerPageWithTheTotalOfAllMatches(): void
    {
        for ($i = 1; $i <= 21; ++$i) {
            $this->user(\sprintf('u%02d@example.com', $i), $i);
        }

        $first = $this->users->page(null, 1);
        self::assertSame(21, $first['total']);
        self::assertCount(20, $first['users']);
        self::assertSame('u21@example.com', $first['users'][0]['email']);
        self::assertSame(['u01@example.com'], $this->emails(null, 2));
    }

    public function testARowCarriesFlagsAndNeverTheHashOrTheIdentities(): void
    {
        $password = UserFactory::createOne()->id()->toString();
        $google = UserFactory::new()->provisionedViaGoogle('sub-x')->create()->id()->toString();

        $a = $this->users->find($password);
        $b = $this->users->find($google);
        self::assertNotNull($a);
        self::assertNotNull($b);
        self::assertSame([true, false, false], [$a['hasPassword'], $a['hasGoogle'], $a['verified']]);
        self::assertSame([false, true, true], [$b['hasPassword'], $b['hasGoogle'], $b['verified']]);
        self::assertSame(['ROLE_USER'], $a['roles']);
        self::assertNull($a['emailVerifiedAt']);
        self::assertNotNull($b['emailVerifiedAt']);
        self::assertSame(
            ['id', 'email', 'roles', 'registeredAt', 'verified', 'hasPassword', 'hasGoogle', 'emailVerifiedAt'],
            array_keys($b),
        );
    }

    public function testAnUnknownOrMalformedIdIsNull(): void
    {
        self::assertNull($this->users->find('0193a000-0000-7000-8000-00000000dead'));
        self::assertNull($this->users->find('nope'));
    }
}
