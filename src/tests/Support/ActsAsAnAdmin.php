<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Domain\Identity\ValueObject\Email;
use App\Domain\Identity\ValueObject\UserId;
use App\Tests\Factory\UserFactory;
use App\Tests\Fixture\QueryRecordingStatement;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;

/**
 * The admin-users functional tests' shared helpers. Ada is the admin (granted before sign-in).
 * For a `WebTestCase` with `$this->client` (`disableReboot()` called) and `ClearsRateLimiters`.
 */
trait ActsAsAnAdmin
{
    use MintsCsrfTokens;
    use RegistersAUserWithKnownCredentials;
    use SignsInThroughTheLoginForm;

    private const string PASSWORD = 'a-correct-password-1';

    private KernelBrowser $client;
    private Connection $db;

    private function bootClient(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->clearRateLimiterPool();
        $db = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $db);
        $this->db = $db;
    }

    private function signInAsAda(): string
    {
        $ada = $this->registerUserWithKnownCredentials('ada@example.com', self::PASSWORD, verified: true, admin: true);
        $this->signInThroughTheLoginForm($this->client, 'ada@example.com', self::PASSWORD);

        return $ada->id()->toString();
    }

    /** An unverified password account with a chosen id, so list order is deterministic. */
    private function member(string $email, int $n = 1): string
    {
        return UserFactory::createOne([
            'id' => UserId::fromString(\sprintf('0193a000-0000-7000-8000-%012d', $n)),
            'email' => Email::fromString($email),
        ])->id()->toString();
    }

    /** @return array<string, mixed> */
    private function userRow(string $email): array
    {
        $row = $this->db->fetchAssociative('SELECT *, xmin::text AS xmin FROM identity_user WHERE email = ?', [$email]);
        self::assertIsArray($row, $email);

        return $row;
    }

    private function userCount(): int
    {
        return $this->rowsIn('identity_user');
    }

    private function rowsIn(string $table): int
    {
        $count = $this->db->fetchOne('SELECT COUNT(*) FROM '.$table);
        self::assertIsInt($count);

        return $count;
    }

    /**
     * Every statement the request sent except Symfony's refresh of the signed-in user (Doctrine's
     * `t0` alias), which is not the page's.
     *
     * @return list<string>
     */
    private function recorded(string $path): array
    {
        $pdo = $this->db->getNativeConnection();
        self::assertInstanceOf(\PDO::class, $pdo);
        QueryRecordingStatement::install($pdo);
        try {
            $this->client->request('GET', $path);
        } finally {
            $sql = QueryRecordingStatement::uninstall($pdo);
        }

        return array_values(array_filter($sql, static fn (string $s): bool => !str_contains($s, 'identity_user t0')));
    }

    private function flashes(): string
    {
        return $this->client->followRedirect()->filter('main .flash')->text('');
    }
}
