<?php

declare(strict_types=1);

namespace App\Tests\Functional\Notification;

use App\Application\Notification\Command\MatchSearchAlerts;
use App\Application\Notification\Handler\MatchSearchAlertsHandler;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Messenger\Stamp\HandledStamp;
use Symfony\Component\Yaml\Yaml;

/**
 * search-alert-match AC-15 (`DefaultScheduleTest`'s style): the prod routing is pinned by parsing the
 * YAML — the test environment overrides it to `sync`, so no other test can see `async` — and the
 * handler is proved registered on the default bus by dispatching through it.
 */
final class MessengerRoutingTest extends KernelTestCase
{
    private const string MESSAGE = 'App\Application\Notification\Command\MatchSearchAlerts';

    private function at(string ...$path): mixed
    {
        $node = Yaml::parseFile(\dirname(__DIR__, 3).'/config/packages/messenger.yaml');
        foreach ($path as $key) {
            self::assertIsArray($node, 'No such path in messenger.yaml: '.implode('.', $path));
            $node = $node[$key] ?? null;
        }

        return $node;
    }

    public function testTheMessageIsRoutedToAsyncInEveryEnvironment(): void
    {
        self::assertSame('async', $this->at('framework', 'messenger', 'routing', self::MESSAGE));
    }

    public function testTheMessageIsRoutedToSyncOnlyUnderTest(): void
    {
        self::assertSame('sync', $this->at('when@test', 'framework', 'messenger', 'routing', self::MESSAGE));
        $config = Yaml::parseFile(\dirname(__DIR__, 3).'/config/packages/messenger.yaml');
        self::assertIsArray($config);
        self::assertSame([], array_diff_key($config, ['framework' => 1, 'when@test' => 1]), 'No other environment block may route the message to sync.');
        self::assertSame(MatchSearchAlerts::class, self::MESSAGE);
    }

    public function testTheHandlerIsRegisteredForTheMessageOnTheDefaultBus(): void
    {
        self::bootKernel();
        $bus = self::getContainer()->get('messenger.default_bus');
        self::assertInstanceOf(MessageBusInterface::class, $bus);

        $envelope = $bus->dispatch(new MatchSearchAlerts('018f5b2a-0000-7000-8000-0000000000f1', '018f5b2a-0000-7000-8000-0000000000a1'));

        $handled = $envelope->all(HandledStamp::class);
        self::assertCount(1, $handled, 'Exactly one handler (sync under test) ran for the message.');
        $stamp = $handled[0];
        self::assertInstanceOf(HandledStamp::class, $stamp);
        self::assertStringContainsString(MatchSearchAlertsHandler::class, $stamp->getHandlerName());
    }
}
