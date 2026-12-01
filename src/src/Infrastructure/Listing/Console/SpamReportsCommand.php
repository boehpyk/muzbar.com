<?php

declare(strict_types=1);

namespace App\Infrastructure\Listing\Console;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * The owner's read of the spam reports (ADR-0030 plan D16): one row per buyer with at least one
 * reported enquiry, most-reported first. A report is a fact, not a verdict (D15) — this prints the
 * facts and decides nothing; suspending a member is a future Identity slice.
 *
 * **Ids only.** It never joins `identity_user` (ADR-0019 d.4 — that table is Identity's), and an
 * address in terminal scrollback is an address in a screenshot. The owner maps a buyer id to an
 * account by hand with `dbal:run-sql`. Read-only: one `SELECT`, no lock, no transaction.
 *
 * ponytail: a full scan of `listing_enquiry`, no index — add a partial index on `(buyer_id) WHERE
 * reported_at IS NOT NULL` if this ever takes more than a second.
 */
#[AsCommand(
    name: 'muzbar:listing:spam-reports',
    description: 'Lists buyers whose enquiries sellers reported as spam (ids only, read-only).',
)]
final class SpamReportsCommand extends Command
{
    public function __construct(
        private readonly Connection $connection,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Show at most this many buyers (positive integer)', '50');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);

        $limit = filter_var($input->getOption('limit'), \FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if (false === $limit) {
            $io->error('--limit must be a positive whole number.');

            return Command::INVALID;
        }

        /** @var list<array{buyer_id: string, reported: int, sent: int, last_reported_at: string}> $rows */
        $rows = $this->connection->fetchAllAssociative(
            'SELECT buyer_id,
                    count(*) FILTER (WHERE reported_at IS NOT NULL) AS reported,
                    count(*) AS sent,
                    max(reported_at) AS last_reported_at
             FROM listing_enquiry
             GROUP BY buyer_id
             HAVING count(*) FILTER (WHERE reported_at IS NOT NULL) > 0
             ORDER BY reported DESC, last_reported_at DESC
             LIMIT :limit',
            ['limit' => $limit],
            ['limit' => ParameterType::INTEGER],
        );

        if ([] === $rows) {
            $io->writeln('No spam reports.');

            return Command::SUCCESS;
        }

        $io->table(
            ['buyer_id', 'reported', 'sent', 'last_reported_at'],
            array_map(static fn (array $row): array => [$row['buyer_id'], $row['reported'], $row['sent'], $row['last_reported_at']], $rows),
        );

        return Command::SUCCESS;
    }
}
