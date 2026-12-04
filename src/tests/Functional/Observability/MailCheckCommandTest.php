<?php

declare(strict_types=1);

namespace App\Tests\Functional\Observability;

use App\Infrastructure\Shared\Observability\MailCheckCommand;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Bundle\FrameworkBundle\Test\MailerAssertionsTrait;
use Symfony\Component\Console\Exception\RuntimeException;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Mime\Email;

/**
 * phase2-gate AC-11 (two production mails), AC-12 (input contract), AC-13 (writes nothing, reads no one).
 * Mail is routed `sync` under `APP_ENV=test`, so `MailerAssertionsTrait` sees what the worker would send.
 */
final class MailCheckCommandTest extends KernelTestCase
{
    use MailerAssertionsTrait;

    private const string ADDRESS = 'owner@example.com';

    protected function setUp(): void
    {
        self::bootKernel();
    }

    private function check(string $address = self::ADDRESS): CommandTester
    {
        self::assertNotNull(self::$kernel);
        $tester = new CommandTester((new Application(self::$kernel))->find('muzbar:ops:mail-check'));
        $tester->execute(['address' => $address], ['capture_stderr_separately' => true]);

        return $tester;
    }

    /**
     * @return array{Email, Email}
     */
    private function twoMails(): array
    {
        self::assertEmailCount(2);
        $renewal = self::getMailerMessage(0);
        $alert = self::getMailerMessage(1);
        self::assertInstanceOf(Email::class, $renewal);
        self::assertInstanceOf(Email::class, $alert);

        return [$renewal, $alert];
    }

    /**
     * @return array<string, int>
     */
    private function rowCounts(): array
    {
        $db = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $db);
        $counts = [];
        foreach ($db->fetchFirstColumn("SELECT table_name FROM information_schema.tables WHERE table_schema = 'public' AND table_type = 'BASE TABLE' ORDER BY 1") as $table) {
            self::assertIsString($table);
            $n = $db->fetchOne('SELECT COUNT(*) FROM "'.$table.'"');
            self::assertIsNumeric($n);
            $counts[$table] = (int) $n;
        }

        return $counts;
    }

    public function testItQueuesExactlyTwoMailsToTheAddressAloneAndSaysSo(): void
    {
        $tester = $this->check();

        self::assertSame(0, $tester->getStatusCode());
        [$renewal, $alert] = $this->twoMails();
        foreach ([$renewal, $alert] as $mail) {
            self::assertSame([self::ADDRESS], array_map(static fn ($a): string => $a->getAddress(), $mail->getTo()));
            self::assertSame([], $mail->getCc());
            self::assertSame([], $mail->getBcc());
            self::assertSame([], $mail->getReplyTo());
            self::assertFalse($mail->getHeaders()->has('Reply-To'));
        }
        $out = $tester->getDisplay();
        self::assertStringContainsString('renewal', $out);
        self::assertStringContainsString('alert', $out);
        self::assertStringContainsString('messenger-worker', $out);
    }

    public function testTheRenewalMailIsTheProductionOneDatedThreeDaysAhead(): void
    {
        $before = (new \DateTimeImmutable('+3 days', new \DateTimeZone('UTC')))->format('j F Y');
        $this->check();
        $after = (new \DateTimeImmutable('+3 days', new \DateTimeZone('UTC')))->format('j F Y');
        [$renewal] = $this->twoMails();

        self::assertMatchesRegularExpression(
            '/^Your listing “Fender Player Stratocaster, 3-Tone Sunburst” expires on ('.preg_quote($before, '/').'|'.preg_quote($after, '/').')$/u',
            (string) $renewal->getSubject(),
        );
        foreach ([(string) $renewal->getTextBody(), html_entity_decode((string) $renewal->getHtmlBody())] as $body) {
            self::assertStringContainsString('http://localhost/sell/drafts', $body);
        }
        self::assertFalse($renewal->getHeaders()->has('List-Unsubscribe'));
    }

    public function testTheAlertMailIsTheProductionOneWithTheOneClickHeadersMatchingItsBodyLink(): void
    {
        $this->check();
        [, $alert] = $this->twoMails();

        self::assertSame('New on muzbar: “Fender Player Stratocaster, 3-Tone Sunburst”', $alert->getSubject());
        $header = $alert->getHeaders()->get('List-Unsubscribe')?->getBodyAsString();
        self::assertNotNull($header);
        self::assertSame(1, preg_match('#^<(http://localhost/unsubscribe/alert/[0-9a-f-]{36}/[A-Za-z0-9_-]{43})>$#', $header, $m));
        self::assertSame('List-Unsubscribe=One-Click', $alert->getHeaders()->get('List-Unsubscribe-Post')?->getBodyAsString());
        foreach ([(string) $alert->getTextBody(), html_entity_decode((string) $alert->getHtmlBody())] as $body) {
            self::assertStringContainsString($m[1] ?? '', $body, 'The header and the "Stop these emails" link must be one URL.');
            self::assertStringContainsString('649.00 EUR', $body);
        }
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function refusedAddresses(): iterable
    {
        yield 'not an address' => ['not-an-address'];
        yield 'an embedded newline' => ["a\nb@example.com"];
        yield 'empty' => [''];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('refusedAddresses')]
    public function testAnAddressIdentityRefusesExitsTwoWithOneLineAndSendsNothing(string $address): void
    {
        $tester = $this->check($address);

        self::assertSame(2, $tester->getStatusCode());
        self::assertEmailCount(0);
        self::assertSame('Not an email address Identity accepts; no mail queued.', trim($tester->getErrorOutput()));
        self::assertSame('', $tester->getDisplay());
    }

    public function testAMissingArgumentIsSymfonysUsageError(): void
    {
        self::assertNotNull(self::$kernel);
        $tester = new CommandTester((new Application(self::$kernel))->find('muzbar:ops:mail-check'));

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Not enough arguments');
        $tester->execute([]);
    }

    public function testARunChangesNoRowInAnyTable(): void
    {
        $before = $this->rowCounts();

        $this->check();

        self::assertEmailCount(2);
        self::assertSame($before, $this->rowCounts());
    }

    public function testItInjectsNoRepositoryConnectionEntityManagerOrLogger(): void
    {
        $types = array_map(
            static fn (\ReflectionParameter $p): string => $p->getType() instanceof \ReflectionNamedType ? $p->getType()->getName() : '?',
            (new \ReflectionMethod(MailCheckCommand::class, '__construct'))->getParameters(),
        );

        self::assertSame([
            \App\Infrastructure\Identity\Integration\RenewalRemindersForListing::class,
            \App\Infrastructure\Identity\Integration\SubscribersForNotification::class,
            \App\Domain\Shared\Port\Clock::class,
            \Symfony\Component\Mailer\MailerInterface::class,
        ], $types);
    }
}
