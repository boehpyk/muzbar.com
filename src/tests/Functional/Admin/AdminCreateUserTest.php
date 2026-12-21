<?php

declare(strict_types=1);

namespace App\Tests\Functional\Admin;

use App\Tests\Support\ActsAsAnAdmin;
use App\Tests\Support\ClearsRateLimiters;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Doctrine\ORM\Events;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;
use Symfony\Component\Mime\Email as MimeEmail;

/** admin-users AC-4…AC-7: create by email only, and the whole way to a first sign-in. */
final class AdminCreateUserTest extends WebTestCase
{
    use ActsAsAnAdmin;
    use ClearsRateLimiters;

    protected function setUp(): void
    {
        $this->bootClient();
    }

    private function create(string $email): Crawler
    {
        $this->client->request('GET', '/admin/users/new');

        return $this->client->submitForm('Create account', ['create_user_form[email]' => $email]);
    }

    public function testTheFormAsksForAnEmailAndNothingElse(): void
    {
        $this->signInAsAda();

        $page = $this->client->request('GET', '/admin/users/new');

        self::assertSame(
            ['create_user_form[email]', 'create_user_form[_token]'],
            $page->filter('main input, main select, main textarea')->each(static fn (Crawler $i): string => (string) $i->attr('name')),
        );
    }

    public function testCreatingMakesACredentiallessAccountAndSendsOneVerificationMail(): void
    {
        $this->signInAsAda();

        $this->create('  New.Shop@Example.com ');

        self::assertResponseStatusCodeSame(303);
        self::assertEmailCount(1);
        $mail = self::getMailerMessage();
        self::assertInstanceOf(MimeEmail::class, $mail);
        self::assertSame('new.shop@example.com', $mail->getTo()[0]->getAddress());
        self::assertStringContainsString('/verify-email/', (string) $mail->getHtmlBody());

        $row = $this->userRow('new.shop@example.com');
        self::assertNull($row['password_hash']);
        self::assertSame('[]', $row['oauth_identities']);
        self::assertNull($row['email_verified_at']);
        self::assertSame('["ROLE_USER"]', $row['roles']);
        self::assertIsString($row['id']);
        self::assertResponseRedirects('/admin/users/'.$row['id'], 303);
        self::assertSame('Account created. A verification mail was sent.', $this->flashes());
    }

    public function testCreatingWorksWhilePublicRegistrationIsClosed(): void
    {
        $this->signInAsAda();
        $_SERVER['REGISTRATION_OPEN'] = $_ENV['REGISTRATION_OPEN'] = '0';

        try {
            $this->create('closed@example.com');
        } finally {
            $_SERVER['REGISTRATION_OPEN'] = $_ENV['REGISTRATION_OPEN'] = '1';
        }

        self::assertResponseStatusCodeSame(303);
        self::assertNull($this->userRow('closed@example.com')['password_hash']);
    }

    /** @return iterable<string, array{string}> */
    public static function held(): iterable
    {
        yield 'same' => ['held@example.com'];
        yield 'upper case' => ['HELD@Example.com'];
        yield 'padded' => ['  held@example.com  '];
    }

    #[DataProvider('held')]
    public function testAnEmailAlreadyHeldIsA422OnTheFieldAndWritesNothing(string $email): void
    {
        $this->signInAsAda();
        $this->member('held@example.com');
        $before = $this->userRow('held@example.com');

        $page = $this->create($email);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('An account with this email already exists.', $page->filter('main form')->text());
        self::assertEmailCount(0);
        self::assertSame(2, $this->userCount());
        self::assertSame($before, $this->userRow('held@example.com'));
    }

    public function testALostRaceIsTheSame422(): void
    {
        $this->signInAsAda();
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        // The other request commits the address between the pre-check and the INSERT.
        $em->getEventManager()->addEventListener([Events::onFlush], new class($this->db) {
            public function __construct(private readonly Connection $db)
            {
            }

            public function onFlush(): void
            {
                $this->db->executeStatement("INSERT INTO identity_user (id, email, roles, oauth_identities, registered_at) VALUES ('0193a000-0000-7000-8000-0000000000aa', 'raced@example.com', '[\"ROLE_USER\"]', '[]', now()) ON CONFLICT DO NOTHING");
            }
        });

        $page = $this->create('raced@example.com');

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('An account with this email already exists.', $page->filter('main form')->text());
        self::assertEmailCount(0);
        self::assertSame(2, $this->userCount());
    }

    /** @return iterable<string, array{string, string}> */
    public static function invalid(): iterable
    {
        yield 'no at sign' => ['not-an-email', 'is not a valid email address'];
        yield 'blank' => ['', 'is not a valid email address'];
        yield 'too long' => [str_repeat('a', 64).'@'.str_repeat(str_repeat('b', 60).'.', 2).'com', 'must be at most 180'];
    }

    #[DataProvider('invalid')]
    public function testAnInvalidEmailIsA422WithTheValueObjectsOwnMessage(string $email, string $fragment): void
    {
        $this->signInAsAda();
        $expected = null;
        try {
            \App\Domain\Identity\ValueObject\Email::fromString($email);
        } catch (\App\Domain\Identity\Exception\InvalidEmail $e) {
            $expected = $e->getMessage();
        }
        self::assertIsString($expected);

        $page = $this->create($email);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString($expected, $page->filter('main form')->text(), $fragment);
        self::assertEmailCount(0);
        self::assertSame(1, $this->userCount());
    }

    public function testAPostedRoleIsRefusedAndNothingIsWritten(): void
    {
        $this->signInAsAda();
        $token = $this->client->request('GET', '/admin/users/new')->filter('input[name="create_user_form[_token]"]')->attr('value');

        $this->client->request('POST', '/admin/users/new', ['create_user_form' => ['email' => 'x@example.com', 'roles' => ['ROLE_ADMIN'], '_token' => $token]]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(1, $this->userCount());
    }

    public function testABadCsrfTokenWritesAndSendsNothing(): void
    {
        $this->signInAsAda();

        $this->client->request('POST', '/admin/users/new', ['create_user_form' => ['email' => 'x@example.com', '_token' => 'wrong']]);

        self::assertResponseStatusCodeSame(422);
        self::assertSame(1, $this->userCount());
        self::assertEmailCount(0);
    }

    public function testACreatedPersonCannotSignInUntilTheySetAPasswordThroughTheLink(): void
    {
        $this->signInAsAda();
        $this->create('person@example.com');
        $id = $this->userRow('person@example.com')['id'];
        self::assertIsString($id);

        // No password: the login form answers exactly as it does for a wrong one.
        $this->client->getCookieJar()->clear();
        $this->registerUserWithKnownCredentials('other@example.com', self::PASSWORD, verified: true);
        $wrong = $this->loginError('other@example.com', 'not-the-password');
        self::assertNotSame('', $wrong);
        self::assertSame($wrong, $this->loginError('person@example.com', 'any-password-at-all-1'));
        $this->client->request('GET', '/account');
        self::assertResponseRedirects('http://localhost/login');

        // The admin sends the link.
        $this->client->getCookieJar()->clear();
        $this->signInThroughTheLoginForm($this->client, 'ada@example.com', self::PASSWORD);
        $this->client->request('POST', '/admin/users/'.$id.'/send-password-link', ['_token' => $this->mintCsrfToken($this->client, 'send-password-link-'.$id)]);
        self::assertResponseStatusCodeSame(303);
        $mail = self::getMailerMessage();
        self::assertInstanceOf(MimeEmail::class, $mail);
        self::assertSame(1, preg_match('#/reset-password/[A-Za-z0-9_-]{43}#', (string) $mail->getHtmlBody(), $link));

        // The person uses it.
        $this->client->getCookieJar()->clear();
        $this->client->request('GET', $link[0] ?? '');
        self::assertResponseRedirects('/reset-password');
        $this->client->request('GET', '/reset-password');
        $this->client->submitForm('Set my new password', [
            'new_password_form[plainPassword][first]' => 'the-persons-own-password-1',
            'new_password_form[plainPassword][second]' => 'the-persons-own-password-1',
        ]);
        self::assertResponseRedirects('/login');
        self::assertNotNull($this->userRow('person@example.com')['email_verified_at']);

        $this->signInThroughTheLoginForm($this->client, 'person@example.com', 'the-persons-own-password-1');
        self::assertResponseRedirects('/account');
        $this->client->followRedirect();
        self::assertSelectorTextContains('.account-email', 'person@example.com');
    }

    private function loginError(string $email, string $password): string
    {
        $this->signInThroughTheLoginForm($this->client, $email, $password);

        return $this->client->followRedirect()->filter('p.error')->text('');
    }
}
