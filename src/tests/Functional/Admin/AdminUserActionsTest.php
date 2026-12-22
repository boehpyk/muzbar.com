<?php

declare(strict_types=1);

namespace App\Tests\Functional\Admin;

use App\Domain\Identity\Event\UserEmailVerified;
use App\Domain\Identity\Port\UserRepository;
use App\Infrastructure\Identity\Persistence\Doctrine\DoctrineUserRepository;
use App\Infrastructure\Identity\Security\SecurityUser;
use App\Tests\Factory\UserFactory;
use App\Tests\Fixture\QueryRecordingStatement;
use App\Tests\Fixture\StaleEmailLookupUserRepository;
use App\Tests\Support\ActsAsAnAdmin;
use App\Tests\Support\ClearsRateLimiters;
use Doctrine\ORM\EntityManagerInterface;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Mime\Email as MimeEmail;
use Symfony\Component\RateLimiter\RateLimiterFactoryInterface;

/** admin-users AC-8, AC-9, AC-10 and the failure contract of the two actions. */
final class AdminUserActionsTest extends WebTestCase
{
    use ActsAsAnAdmin;
    use ClearsRateLimiters;

    private const string UNKNOWN_ID = '0193a000-0000-7000-8000-00000000dead';

    protected function setUp(): void
    {
        $this->bootClient();
    }

    private function post(string $id, string $action, ?string $token = null): void
    {
        $this->client->request('POST', '/admin/users/'.$id.'/'.$action, ['_token' => $token ?? $this->mintCsrfToken($this->client, $action.'-'.$id)]);
    }

    /** @return \ArrayObject<int, UserEmailVerified> */
    private function verifiedEvents(): \ArrayObject
    {
        /** @var \ArrayObject<int, UserEmailVerified> $seen */
        $seen = new \ArrayObject();
        $dispatcher = self::getContainer()->get('event_dispatcher');
        self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
        $dispatcher->addListener(UserEmailVerified::class, static function (UserEmailVerified $event) use ($seen): void {
            $seen->append($event);
        });

        return $seen;
    }

    private function resetRequests(): int
    {
        return $this->rowsIn('identity_password_reset_request');
    }

    public function testVerifyingAnUnverifiedAccountVerifiesItWithOneEvent(): void
    {
        $this->signInAsAda();
        $id = $this->member('member@example.com');
        $events = $this->verifiedEvents();

        $this->post($id, 'verify-email');

        self::assertResponseRedirects('/admin/users/'.$id, 303);
        self::assertSame('Email marked as verified.', $this->flashes());
        self::assertNotNull($this->userRow('member@example.com')['email_verified_at']);
        self::assertCount(1, $events);
    }

    public function testVerifyingAVerifiedAccountSaysSoAndWritesNothing(): void
    {
        $this->signInAsAda();
        $id = UserFactory::new()->verified(new \DateTimeImmutable('2026-01-01T00:00:00+00:00'))->create()->id()->toString();
        $email = $this->db->fetchOne('SELECT email FROM identity_user WHERE id = ?', [$id]);
        self::assertIsString($email);
        $before = $this->userRow($email);
        $events = $this->verifiedEvents();
        $token = $this->mintCsrfToken($this->client, 'verify-email-'.$id);

        $pdo = $this->db->getNativeConnection();
        self::assertInstanceOf(\PDO::class, $pdo);
        QueryRecordingStatement::install($pdo);
        try {
            $this->post($id, 'verify-email', $token);
        } finally {
            $sql = QueryRecordingStatement::uninstall($pdo);
        }

        self::assertSame('Already verified.', $this->flashes());
        self::assertSame($before, $this->userRow($email));
        self::assertCount(0, $events);
        self::assertSame([], array_values(preg_grep('/^\s*(INSERT|UPDATE|DELETE)/i', $sql) ?: []));
    }

    public function testSendingAPasswordLinkMailsTheStoredAddressOnce(): void
    {
        $this->signInAsAda();
        $id = $this->member('member@example.com');

        $this->post($id, 'send-password-link');

        self::assertResponseRedirects('/admin/users/'.$id, 303);
        self::assertEmailCount(1);
        $mail = self::getMailerMessage();
        self::assertInstanceOf(MimeEmail::class, $mail);
        self::assertSame('member@example.com', $mail->getTo()[0]->getAddress());
        self::assertMatchesRegularExpression('#/reset-password/[A-Za-z0-9_-]{43}#', (string) $mail->getHtmlBody());
        self::assertStringContainsString('expires in 1 hour', (string) $mail->getTextBody());
        self::assertSame(1, $this->resetRequests());
        self::assertSame('Password link sent.', $this->flashes());
    }

    public function testTheAdminsSendNeitherMeetsNorSpendsThePublicLimiter(): void
    {
        $this->signInAsAda();
        $id = $this->member('member@example.com');
        $factory = self::getContainer()->get('limiter.password_reset_request');
        self::assertInstanceOf(RateLimiterFactoryInterface::class, $factory);

        $this->post($id, 'send-password-link');
        self::assertSame(5, $factory->create('127.0.0.1')->consume(0)->getRemainingTokens(), 'The public bucket was spent.');

        $factory->create('127.0.0.1')->consume(5);
        $this->post($id, 'send-password-link');

        self::assertResponseStatusCodeSame(303);
        self::assertEmailCount(1);
    }

    public function testAFourthLinkInAnHourIsAnErrorFlashWithNoMailAndTheLiveLinkUntouched(): void
    {
        $this->signInAsAda();
        $id = $this->member('member@example.com');
        for ($i = 0; $i < 3; ++$i) {
            $this->post($id, 'send-password-link');
            self::assertEmailCount(1);
        }
        $before = $this->db->fetchAllAssociative('SELECT *, xmin::text FROM identity_password_reset_request ORDER BY id');

        $this->post($id, 'send-password-link');

        self::assertResponseRedirects('/admin/users/'.$id, 303);
        self::assertEmailCount(0);
        self::assertSame($before, $this->db->fetchAllAssociative('SELECT *, xmin::text FROM identity_password_reset_request ORDER BY id'));
        $page = $this->client->followRedirect();
        self::assertSame('Three password links were sent in the last hour. Try again later.', $page->filter('main .flash-error')->text(''));
    }

    /** @return iterable<string, array{string}> */
    public static function actions(): iterable
    {
        yield 'verify' => ['verify-email'];
        yield 'link' => ['send-password-link'];
    }

    #[DataProvider('actions')]
    public function testABadTokenIsTheSame403ForAKnownAndAnUnknownIdAndWritesNothing(string $action): void
    {
        $this->signInAsAda();
        $id = $this->member('member@example.com');
        $other = $this->member('other@example.com', 2);
        $before = $this->userRow('member@example.com');

        foreach ([$id, self::UNKNOWN_ID] as $target) {
            $this->post($target, $action, 'wrong');
            self::assertResponseStatusCodeSame(403, $target);
        }
        $this->post($id, $action, $this->mintCsrfToken($this->client, $action.'-'.$other));
        self::assertResponseStatusCodeSame(403, 'Tokens are per id.');
        $this->post('not-a-uuid', $action, 'wrong');
        self::assertResponseStatusCodeSame(404);

        self::assertSame($before, $this->userRow('member@example.com'));
        self::assertSame(0, $this->resetRequests());
        self::assertEmailCount(0);
    }

    #[DataProvider('actions')]
    public function testAnUnknownIdWithAValidTokenIsA404AndGetIsA405(string $action): void
    {
        $this->signInAsAda();
        $id = $this->member('member@example.com');

        $this->post(self::UNKNOWN_ID, $action);
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/admin/users/'.$id.'/'.$action);
        self::assertResponseStatusCodeSame(405);
        self::assertEmailCount(0);
    }

    #[DataProvider('actions')]
    public function testAnAccountThatVanishedBetweenTheLookupAndTheHandlerIsA404(string $action): void
    {
        $ada = UserFactory::new()->verified()->admin()->create();
        $id = $this->member('member@example.com');
        $em = self::getContainer()->get(EntityManagerInterface::class);
        self::assertInstanceOf(EntityManagerInterface::class, $em);
        // The page's own read still finds the row; the handler's lookup by email no longer does.
        self::getContainer()->set(DoctrineUserRepository::class, new StaleEmailLookupUserRepository(new DoctrineUserRepository($em)));
        self::assertInstanceOf(StaleEmailLookupUserRepository::class, self::getContainer()->get(UserRepository::class));
        $this->client->loginUser(SecurityUser::fromDomainUser($ada));

        $this->post($id, $action);

        self::assertResponseStatusCodeSame(404);
        self::assertEmailCount(0);
    }
}
