<?php

declare(strict_types=1);

namespace App\Tests\Functional\Admin;

use App\Tests\Support\ActsAsAnAdmin;
use App\Tests\Support\ClearsRateLimiters;
use App\Tests\Support\ReadsSentryEvents;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\LogRecord;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * admin-users AC-11: an address appears only in `/admin/users*` page content — never in a flash, an
 * `app` log record at warning or above, or a Sentry event.
 */
final class AdminUserPrivacyTest extends WebTestCase
{
    use ActsAsAnAdmin;
    use ClearsRateLimiters;
    use ReadsSentryEvents;

    protected function setUp(): void
    {
        $this->bootClient();
    }

    public function testNoActionPutsAnAddressInAFlashALogOrSentry(): void
    {
        $this->signInAsAda();
        $id = $this->member('canary.member@example.com');
        $flashes = [];
        $collect = function () use (&$flashes): void {
            if (303 === $this->client->getResponse()->getStatusCode()) {
                $flashes[] = $this->flashes();
            }
            $this->assertNothingLeaked();
        };
        $create = function (string $email) use ($collect): void {
            $this->client->request('GET', '/admin/users/new');
            $this->client->submitForm('Create account', ['create_user_form[email]' => $email]);
            $collect();
        };
        $act = function (string $action) use ($id, $collect): void {
            $this->client->request('POST', '/admin/users/'.$id.'/'.$action, ['_token' => $this->mintCsrfToken($this->client, $action.'-'.$id)]);
            $collect();
        };

        $create('canary.created@example.com');
        $create('canary.created@example.com');
        $create('canary.invalid@@example.com');
        $act('verify-email');
        $act('verify-email');
        for ($i = 0; $i < 4; ++$i) {
            $act('send-password-link');
        }

        self::assertCount(7, $flashes);
        foreach ($flashes as $flash) {
            self::assertNotSame('', $flash);
            self::assertStringNotContainsString('@', $flash);
        }
    }

    private function assertNothingLeaked(): void
    {
        // Registered by config/packages/test/ only; PHPStan's container is the dev one.
        // @phpstan-ignore symfonyContainer.serviceNotFound
        $handler = self::getContainer()->get(TestHandler::class);
        self::assertInstanceOf(TestHandler::class, $handler);
        $leaky = array_filter($handler->getRecords(), static fn (LogRecord $r): bool => 'app' === $r->channel && $r->level->value >= Level::Warning->value);
        foreach ($leaky as $record) {
            self::assertStringNotContainsString('canary', $record->message.print_r($record->context, true), $record->message);
        }
        self::assertStringNotContainsString('canary', serialize($this->sentryEvents()));
    }

    public function testNoOtherAdminPageCarriesAMembersAddress(): void
    {
        $this->signInAsAda();
        $this->member('canary.member@example.com');

        foreach (['/admin/categories', '/admin/articles', '/admin/places', '/admin/listings'] as $path) {
            $this->client->request('GET', $path);
            self::assertResponseIsSuccessful($path);
            self::assertStringNotContainsString('canary', (string) $this->client->getResponse()->getContent(), $path);
        }
    }
}
