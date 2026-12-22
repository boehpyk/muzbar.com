<?php

declare(strict_types=1);

namespace App\Tests\Functional\Admin;

use App\Tests\Factory\UserFactory;
use App\Tests\Support\ActsAsAnAdmin;
use App\Tests\Support\ClearsRateLimiters;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/** admin-users AC-1, AC-2, AC-3, AC-10 (GETs), and the pages' half of AC-12. */
final class AdminUsersTest extends WebTestCase
{
    use ActsAsAnAdmin;
    use ClearsRateLimiters;

    private const string UNKNOWN_ID = '0193a000-0000-7000-8000-00000000dead';

    protected function setUp(): void
    {
        $this->bootClient();
    }

    /** @return list<string> */
    private function emailsIn(Crawler $page): array
    {
        return $page->filter('main table tbody tr td:first-child')->each(static fn (Crawler $td): string => $td->text());
    }

    /** @return list<array{string, string}> */
    private static function routes(): array
    {
        return [
            ['GET', '/admin/users'],
            ['GET', '/admin/users/new'],
            ['POST', '/admin/users/new'],
            ['GET', '/admin/users/{id}'],
            ['POST', '/admin/users/{id}/verify-email'],
            ['POST', '/admin/users/{id}/send-password-link'],
            ['POST', '/admin/users/{id}/erase'],
        ];
    }

    public function testAnonymousVisitorsAreSentToLoginAndAMemberGetsA403OnEveryRoute(): void
    {
        $id = $this->member('target@example.com');

        foreach (self::routes() as [$method, $path]) {
            $this->client->request($method, str_replace('{id}', $id, $path));
            self::assertResponseRedirects('http://localhost/login', 302, $method.' '.$path);
        }

        $this->registerUserWithKnownCredentials('bob@example.com', self::PASSWORD, verified: true);
        $this->signInThroughTheLoginForm($this->client, 'bob@example.com', self::PASSWORD);
        foreach (self::routes() as [$method, $path]) {
            $this->client->request($method, str_replace('{id}', $id, $path));
            self::assertResponseStatusCodeSame(403, $method.' '.$path);
        }
        self::assertNull($this->userRow('target@example.com')['email_verified_at']);
    }

    public function testTheListShowsEveryAccountNewestFirstWithItsStateInOneStatement(): void
    {
        $this->signInAsAda();
        $this->member('older@example.com', 1);
        $this->member('newer@example.com', 2);

        $page = $this->client->request('GET', '/admin/users');

        self::assertResponseIsSuccessful();
        // Ada's id is a real UUIDv7, newer than the fixtures'.
        self::assertSame(['ada@example.com', 'newer@example.com', 'older@example.com'], $this->emailsIn($page));
        self::assertStringContainsString('3 accounts', $page->filter('main')->text());
        $ada = $page->filter('main table tbody tr')->first()->filter('td')->each(static fn (Crawler $td): string => $td->text());
        self::assertSame(['ada@example.com', 'Yes', 'Set', '—', 'ROLE_USER, ROLE_ADMIN', gmdate('Y-m-d')], $ada);

        $sql = $this->recorded('/admin/users?q=er&page=1');
        self::assertCount(1, $sql, implode(' | ', $sql));
    }

    public function testTheListShowsAGoogleAccountAsLinkedWithoutAPassword(): void
    {
        $this->signInAsAda();
        UserFactory::new()->provisionedViaGoogle('sub-list')->create(['email' => \App\Domain\Identity\ValueObject\Email::fromString('g@example.com')]);

        $row = $this->client->request('GET', '/admin/users?q=g@example')->filter('main table tbody tr td')->each(static fn (Crawler $td): string => $td->text());

        self::assertSame(['Yes', '—', 'Linked'], \array_slice($row, 1, 3));
    }

    /** @return iterable<string, array{string, list<string>}> */
    public static function searches(): iterable
    {
        $all = ['ada@example.com', 'bob_x@example.com', 'bobby@example.com'];

        yield 'percent matches only a literal percent' => ['q=%25', []];
        yield 'underscore matches only a literal underscore' => ['q=_', ['bob_x@example.com']];
        yield 'case insensitive' => ['q=BOBBY', ['bobby@example.com']];
        yield 'trimmed' => ['q=%20bobby%20', ['bobby@example.com']];
        yield 'exactly 180 characters is searched' => ['q='.str_repeat('a', 180), []];
        yield 'blank' => ['q=%20%20', $all];
        yield 'array' => ['q[]=x', $all];
        yield 'too long' => ['q='.str_repeat('a', 181), $all];
        yield 'invalid UTF-8' => ['q=a%C3', $all];
        yield 'NUL' => ['q=a%00b', $all];
        yield 'control character' => ['q=a%01b', $all];
        yield 'negative page' => ['page=-1', $all];
        yield 'word page' => ['page=x', $all];
        yield 'page array' => ['page[]=2', $all];
        yield 'page past the bound' => ['page=10001', $all];
    }

    /** @param list<string> $expected */
    #[DataProvider('searches')]
    public function testSearchFiltersOrTheBadValueIsDropped(string $query, array $expected): void
    {
        $this->signInAsAda();
        $this->member('bobby@example.com', 1);
        $this->member('bob_x@example.com', 2);

        $page = $this->client->request('GET', '/admin/users?'.$query);

        self::assertResponseStatusCodeSame(200);
        self::assertSame($expected, $this->emailsIn($page));
    }

    public function testTheLastAllowedPageIsNotTurnedIntoPageOne(): void
    {
        $this->signInAsAda();

        self::assertSame([], $this->emailsIn($this->client->request('GET', '/admin/users?page=10000')));
    }

    public function testTwentyOnAPageAndThePagerCarriesTheSearch(): void
    {
        $this->signInAsAda();
        for ($i = 1; $i <= 41; ++$i) {
            $this->member(\sprintf('zz%02d@example.com', $i), $i);
        }

        $first = $this->client->request('GET', '/admin/users?q=zz');
        self::assertCount(20, $this->emailsIn($first));
        self::assertCount(0, $first->filter('nav a[rel="prev"]'));
        self::assertSame('/admin/users?q=zz&page=2', $first->filter('nav a[rel="next"]')->attr('href'));

        $second = $this->client->request('GET', '/admin/users?q=zz&page=2');
        self::assertSame('/admin/users?q=zz', $second->filter('nav a[rel="prev"]')->attr('href'));
        self::assertSame('/admin/users?q=zz&page=3', $second->filter('nav a[rel="next"]')->attr('href'));

        $third = $this->client->request('GET', '/admin/users?q=zz&page=3');
        self::assertSame(['zz01@example.com'], $this->emailsIn($third));
        self::assertSame('/admin/users?q=zz&page=2', $third->filter('nav a[rel="prev"]')->attr('href'));
        self::assertCount(0, $third->filter('nav a[rel="next"]'));
    }

    /** An address may carry shell syntax (`FILTER_VALIDATE_EMAIL` accepts it); the pasteable command must never contain it. */
    public function testTheConsoleLineNeverCarriesTheStoredAddress(): void
    {
        $this->signInAsAda();
        $id = $this->member('a`id`$HOME@example.com');

        $page = $this->client->request('GET', '/admin/users/'.$id);
        self::assertResponseIsSuccessful();
        $command = $page->filter('main code.admin-user-grant-role')->text();
        self::assertStringNotContainsString('`', $command);
        self::assertStringNotContainsString('$', $command);
        self::assertStringContainsString('<email>', $command);
    }

    public function testTheAccountPageIsOneStatementWithLinksAndReadOnlyRoles(): void
    {
        $this->signInAsAda();
        $id = $this->member('target@example.com');

        $sql = $this->recorded('/admin/users/'.$id);
        self::assertCount(1, $sql, implode(' | ', $sql));

        $page = $this->client->request('GET', '/admin/users/'.$id);
        self::assertResponseIsSuccessful();
        self::assertSame('target@example.com', $page->filter('main h1')->text());
        self::assertSame('make console cmd="muzbar:identity:grant-role <email> ROLE_ADMIN"', $page->filter('main code.admin-user-grant-role')->text());
        $facts = $page->filter('main dl dd')->each(static fn (Crawler $dd): string => $dd->text());
        self::assertSame([$id, 'No', 'Set', 'Not linked', 'ROLE_USER'], [$facts[0], $facts[2], $facts[3], $facts[4], $facts[5]]);
        self::assertCount(1, $page->filter('main a[href="/admin/listings?seller='.$id.'"]'));
        self::assertCount(1, $page->filter('main a[href="/admin/places?owner='.$id.'"]'));

        // No control that edits a role, a password or the email (mutation (f)).
        self::assertSame(
            ['/admin/users/'.$id.'/verify-email', '/admin/users/'.$id.'/send-password-link', '/admin/users/'.$id.'/erase'],
            $page->filter('main form')->each(static fn (Crawler $f): string => (string) $f->attr('action')),
        );
        self::assertSame(['_token', '_token', '_token', 'confirmation'], $page->filter('main input, main select, main textarea')->each(static fn (Crawler $i): string => (string) $i->attr('name')));
    }

    public function testNoAdminUserTemplateHasARoleControl(): void
    {
        $files = glob(self::getContainer()->getParameter('kernel.project_dir').'/templates/identity/admin/*.twig');
        self::assertIsArray($files);
        self::assertGreaterThanOrEqual(3, \count($files));
        foreach ($files as $file) {
            self::assertDoesNotMatchRegularExpression('/path\(\s*\'[^\']*(grant|revoke|role)/i', (string) file_get_contents($file), $file);
        }
    }

    public function testAnUnknownOrMalformedIdIsA404AndAMalformedOneRunsNoStatement(): void
    {
        $this->signInAsAda();

        $this->client->request('GET', '/admin/users/'.self::UNKNOWN_ID);
        self::assertResponseStatusCodeSame(404);
        self::assertSame([], $this->recorded('/admin/users/not-a-uuid'));
        self::assertResponseStatusCodeSame(404);
    }

    public function testNoStatementSelectsTheHashOrTheLinkedIdentities(): void
    {
        $this->signInAsAda();
        $id = $this->member('target@example.com');

        foreach (['/admin/users', '/admin/users/'.$id] as $path) {
            $sql = $this->recorded($path);
            self::assertNotSame([], $sql, $path);
            foreach ($sql as $statement) {
                $rest = str_replace(['password_hash IS NOT NULL', "oauth_identities <> '[]'::jsonb", 'COUNT(*)'], '', $statement);
                self::assertStringNotContainsString('password_hash', $rest, $path);
                self::assertStringNotContainsString('oauth_identities', $rest, $path);
                self::assertStringNotContainsString('*', $rest, $path);
            }
        }
    }

    public function testGetsWriteNothing(): void
    {
        $this->signInAsAda();
        $id = $this->member('target@example.com');

        foreach (['/admin/users', '/admin/users/new', '/admin/users/'.$id] as $path) {
            foreach ($this->recorded($path) as $statement) {
                self::assertDoesNotMatchRegularExpression('/\b(INSERT|UPDATE|DELETE)\b/i', $statement, $path);
            }
            self::assertResponseIsSuccessful();
        }
        self::assertEmailCount(0);
    }

    public function testTheMenuMarksUsersOnEveryAdminUserPageAndNothingElse(): void
    {
        $this->signInAsAda();
        $id = $this->member('target@example.com');

        foreach (['/admin/users', '/admin/users?q=a', '/admin/users/new', '/admin/users/'.$id] as $path) {
            $current = $this->client->request('GET', $path)->filter('nav[aria-label="Admin"] [aria-current="page"]');
            self::assertCount(1, $current, $path);
            self::assertSame('Users', $current->text(), $path);
        }
        self::assertStringContainsString('Members', $this->client->request('GET', '/admin/users')->filter('nav[aria-label="Admin"]')->text());
    }
}
