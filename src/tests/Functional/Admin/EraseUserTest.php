<?php

declare(strict_types=1);

namespace App\Tests\Functional\Admin;

use App\Domain\Identity\ValueObject\Email;
use App\Domain\Identity\ValueObject\Role;
use App\Tests\Factory\CategoryFactory;
use App\Tests\Factory\DirectoryFactory;
use App\Tests\Factory\ListingFactory;
use App\Tests\Factory\UserFactory;
use App\Tests\Support\ActsAsAnAdmin;
use App\Tests\Support\ClearsRateLimiters;
use App\Tests\Support\ReadsSentryEvents;
use Monolog\Handler\TestHandler;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/** identity-erasure AC-1, AC-2, AC-3, AC-6, AC-7, AC-11. */
final class EraseUserTest extends WebTestCase
{
    use ActsAsAnAdmin;
    use ClearsRateLimiters;
    use ReadsSentryEvents;

    private const string UNKNOWN_ID = '0193a000-0000-7000-8000-00000000dead';

    protected function setUp(): void
    {
        $this->bootClient();
    }

    private function erase(string $id, mixed $confirmation, ?string $token = null): void
    {
        $this->client->request('POST', '/admin/users/'.$id.'/erase', [
            '_token' => $token ?? $this->mintCsrfToken($this->client, 'erase-'.$id),
            'confirmation' => $confirmation,
        ]);
    }

    public function testTheFormOnTheAccountPageDeletesTheAccount(): void
    {
        $this->signInAsAda();
        $id = $this->member('canary@example.com');

        $this->client->request('GET', '/admin/users/'.$id);
        $this->client->submitForm('Delete account', ['confirmation' => ' Canary@Example.com ']);

        self::assertResponseRedirects('/admin/users', 303);
        self::assertSame('Account deleted.', $this->flashes());
        self::assertSame(1, $this->userCount());
        $this->client->request('GET', '/admin/users/'.$id);
        self::assertResponseStatusCodeSame(404);
        $this->erase($id, 'canary@example.com');
        self::assertResponseStatusCodeSame(404);

        // AC-11: nothing about them leaves in a log or an event.
        // @phpstan-ignore symfonyContainer.serviceNotFound
        $handler = self::getContainer()->get(TestHandler::class);
        self::assertInstanceOf(TestHandler::class, $handler);
        foreach ($handler->getRecords() as $record) {
            if ('app' === $record->channel) {
                self::assertStringNotContainsString('canary', strtolower($record->message.print_r($record->context, true)));
            }
        }
        self::assertStringNotContainsString('canary', serialize($this->sentryEvents()));
    }

    public function testAWrongConfirmationDeletesNothing(): void
    {
        $this->signInAsAda();
        $id = $this->member('ann@example.com');
        DirectoryFactory::new()->ownedBy($id)->create();

        foreach (['', 'nn@example.com', 'ada@example.com', 'not an address', ['ann@example.com']] as $wrong) {
            $this->erase($id, $wrong);
            self::assertResponseStatusCodeSame(422);
            self::assertSame("Type the account's email to confirm.", $this->client->getCrawler()->filter('#erase-error')->text());
            self::assertSame(2, $this->userCount());
            self::assertSame(1, DirectoryFactory::repository()->count(), 'Their content went before the refusal.');
        }
    }

    public function testAnAdminAccountIsRefusedEvenWithTheRightConfirmation(): void
    {
        $ada = $this->signInAsAda();
        $other = UserFactory::new()->admin()->create(['email' => Email::fromString('other@example.com')])->id()->toString();
        DirectoryFactory::new()->ownedBy($ada)->create();
        DirectoryFactory::new()->ownedBy($other)->create();

        foreach ([$ada => 'ada@example.com', $other => 'other@example.com'] as $id => $email) {
            $this->erase($id, $email);
            self::assertResponseStatusCodeSame(422);
            self::assertSame('An admin account cannot be deleted here. Revoke the role on the console first.', $this->client->getCrawler()->filter('#erase-error')->text());
        }
        self::assertSame(2, $this->userCount());
        self::assertSame(2, DirectoryFactory::repository()->count(), 'Their content went before the refusal.');
    }

    public function testABadTokenIsTheSame403ForAnyIdAndAnUnknownIdIsA404AndGetIsNotAllowed(): void
    {
        $this->signInAsAda();
        $id = $this->member('ann@example.com');

        foreach ([$id, self::UNKNOWN_ID] as $target) {
            $this->erase($target, 'ann@example.com', 'forged');
            self::assertResponseStatusCodeSame(403);
        }
        $this->erase(self::UNKNOWN_ID, 'ann@example.com');
        self::assertResponseStatusCodeSame(404);
        $this->client->request('GET', '/admin/users/'.$id.'/erase');
        self::assertResponseStatusCodeSame(405);
        self::assertSame(2, $this->userCount());
    }

    public function testTheirPublicPagesAre404AndTheListsNoLongerShowThem(): void
    {
        $this->signInAsAda();
        $id = $this->member('ann@example.com');
        $ann = UserFactory::repository()->findOneBy(['email' => Email::fromString('ann@example.com')]);
        self::assertNotNull($ann);
        $listing = '/listings/'.ListingFactory::new()->soldBy($ann)->inCategory(CategoryFactory::createOne())->titled('Zebrawood bass')->published()->create()->id()->toString();
        $place = '/places/'.DirectoryFactory::new()->ownedBy($id)->named('Zebra studio')->published()->create()->id()->toString();
        $pages = ['/browse?q=zebrawood' => 'Zebrawood bass', '/places' => 'Zebra studio'];

        foreach ([$listing, $place] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseStatusCodeSame(200);
        }
        foreach ($pages as $path => $text) {
            self::assertStringContainsString($text, $this->client->request('GET', $path)->filter('main')->text());
        }

        $this->erase($id, 'ann@example.com');
        self::assertResponseStatusCodeSame(303);

        foreach ([$listing, $place] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseStatusCodeSame(404);
        }
        foreach ($pages as $path => $text) {
            self::assertStringNotContainsString($text, $this->client->request('GET', $path)->filter('main')->text());
        }
    }

    public function testASignedInErasedPersonIsAnonymousOnTheirNextRequest(): void
    {
        $ann = $this->registerUserWithKnownCredentials('ann@example.com', self::PASSWORD, verified: true);
        $this->signInThroughTheLoginForm($this->client, 'ann@example.com', self::PASSWORD);
        $this->client->request('GET', '/account');
        self::assertResponseStatusCodeSame(200);
        self::assertNotContains(Role::Admin, $ann->roles());

        // Deleted beside this session, as the admin's own browser would.
        $handler = self::getContainer()->get(\App\Application\Identity\Handler\EraseUserHandler::class);
        self::assertInstanceOf(\App\Application\Identity\Handler\EraseUserHandler::class, $handler);
        $handler(new \App\Application\Identity\Command\EraseUser($ann->id()->toString(), 'ann@example.com'));

        $this->client->request('GET', '/account');
        self::assertResponseRedirects('http://localhost/login', 302);
    }
}
