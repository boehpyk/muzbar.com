<?php

declare(strict_types=1);

namespace App\Infrastructure\Shared\Observability;

use App\Domain\Identity\Exception\InvalidEmail;
use App\Domain\Identity\ValueObject\Email;
use App\Domain\Notification\ValueObject\ListingId;
use App\Domain\Notification\ValueObject\MatchedListing;
use App\Domain\Notification\ValueObject\SearchAlertId;
use App\Domain\Shared\Port\Clock;
use App\Infrastructure\Identity\Integration\RenewalRemindersForListing;
use App\Infrastructure\Identity\Integration\SubscribersForNotification;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Uid\Uuid;

/**
 * The operator's proof that the two mails sellers and members depend on reach a real inbox
 * (phase2-gate plan D5; `sentry-check`'s shape, ADR-0013 d.7). Queues one **renewal** and one
 * **alert** mail to the address typed, composed by the production adapters' own `compose()` and
 * sent through the production `MailerInterface` — in prod the `async` queue, `messenger-worker`
 * and `MAILER_DSN`, the path real mails take. What it skips (selection, claim) no filter sees.
 *
 * Writes nothing and reads no one: no repository, no connection, no logger — the address must never
 * reach a log line (ADR-0013). Fixed content; the listing and unsubscribe links name fresh ids that
 * exist nowhere, so they are inert (a 404; a POST that deletes nothing).
 */
#[AsCommand(
    name: 'muzbar:ops:mail-check',
    description: 'Queue one renewal and one alert mail, composed by the production code, to <address>',
)]
final class MailCheckCommand extends Command
{
    private const string TITLE = 'Fender Player Stratocaster, 3-Tone Sunburst';

    public function __construct(
        private readonly RenewalRemindersForListing $renewals,
        private readonly SubscribersForNotification $alerts,
        private readonly Clock $clock,
        private readonly MailerInterface $mailer,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('address', InputArgument::REQUIRED, 'A fresh test inbox');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $address = $input->getArgument('address');
        \assert(\is_string($address)); // REQUIRED and scalar: Console guarantees a string.

        try {
            $to = Email::fromString($address)->toString();
        } catch (InvalidEmail) {
            // Never echo the input: it may hold a newline, and this must stay one line.
            ($output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output)
                ->writeln('<error>Not an email address Identity accepts; no mail queued.</error>');

            return 2;
        }

        $this->mailer->send($this->renewals->compose($to, self::TITLE, $this->clock->now()->modify('+3 days')));
        $this->mailer->send($this->alerts->compose(
            $to,
            SearchAlertId::fromString(Uuid::v7()->toRfc4122()),
            ['q' => 'stratocaster'],
            new MatchedListing(ListingId::fromString(Uuid::v7()->toRfc4122()), self::TITLE, '649.00', 'EUR'),
        ));

        $output->writeln('Queued 2 mails (renewal, alert) — messenger-worker sends them; check jobs.messenger.');

        return Command::SUCCESS;
    }
}
