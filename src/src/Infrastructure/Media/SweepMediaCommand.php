<?php

declare(strict_types=1);

namespace App\Infrastructure\Media;

use App\Domain\Shared\Port\Clock;
use Psr\Log\LoggerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Deletes the files no row names any more from the directories a `MediaReferences` claims (ADR-0046
 * decision 8). The Scheduler runs it daily at 03:41 UTC inside `messenger-worker`; a hand run is the
 * same code.
 *
 * M-6: `article-body` is unclaimed ON PURPOSE and never swept, because no row names its pictures
 * (`BodyPictures`). Its absence from the report is not a forgotten registration.
 *
 * M-5: EVERY DOUBT ENDS IN "DELETE NOTHING". The originals are not kept, so a wrong delete is final.
 * All lists are read and all deletions worked out before the first one is made. No catch: an
 * exception propagates — exit ≠ 0, `critical` → Sentry — and nothing has been deleted yet.
 *
 * In a claimed directory, a file in use or in upload is safe: its key is written to a row seconds after the file, and is
 * never used again once dropped (an owner that rewrites a row without new files must check that the
 * row still names the key: `ArticleRepository::redescribeHeaderImage()`), so a file unreferenced after 7 days stays unreferenced.
 *
 * It never creates a directory: run as root in dev, it would leave one PHP-FPM cannot write to.
 */
#[AsCommand(
    name: 'muzbar:media:sweep',
    description: 'Deletes stored pictures older than 7 days that nothing refers to.',
)]
final class SweepMediaCommand extends Command
{
    public const int KEEP_DAYS = 7;

    /** @param iterable<MediaReferences> $owners */
    public function __construct(
        private readonly MediaStore $store,
        private readonly iterable $owners,
        private readonly Clock $clock,
        // Autowired by name → `monolog.logger.media` (the channel in `monolog.yaml`).
        private readonly LoggerInterface $mediaLogger,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('dry-run', null, InputOption::VALUE_NONE, 'Report the same numbers, delete nothing');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $dryRun = (bool) $input->getOption('dry-run');

        $keysInUse = $this->keysInUse();
        $threshold = $this->clock->now()->modify(\sprintf('-%d days', self::KEEP_DAYS))->getTimestamp();
        $due = [];
        $report = [];

        foreach ($keysInUse as $directory => $keys) {
            $files = $this->store->files($directory);
            $inUse = array_flip($keys);
            $due[$directory] = array_keys(array_filter(
                $files,
                static fn (array $file): bool => $file['modifiedAt'] < $threshold && !isset($inUse[$file['key']]),
            ));

            // An empty or wrong database looks exactly like this, and would cost every picture.
            if ([] === $keys && [] !== $due[$directory]) {
                throw new \RuntimeException(\sprintf('Nothing refers to any file in "%s", yet %d are due for deletion. Nothing was deleted.', $directory, \count($due[$directory])));
            }

            $expected = array_merge(...array_map(MediaStore::fileNames(...), $keys));
            $report[$directory] = [
                'kept' => \count($files) - \count($due[$directory]),
                'deleted' => \count($due[$directory]),
                'missing' => \count(array_diff($expected, array_keys($files))),
            ];
        }

        $undeletable = 0;

        foreach ($dryRun ? [] : $report as $directory => $counts) {
            $left = \count(array_filter($due[$directory], fn (string $name): bool => !$this->store->delete($directory, $name)));
            $undeletable += $left;
            $report[$directory] = ['kept' => $counts['kept'] + $left, 'deleted' => $counts['deleted'] - $left, 'missing' => $counts['missing']];
        }

        // Every run, including one that deleted nothing: the line is the record that a run happened.
        $this->mediaLogger->info('media sweep run', ['dry_run' => $dryRun, 'undeletable' => $undeletable, 'directories' => $report]);

        foreach ($report as $directory => $counts) {
            $io->writeln(\sprintf('%s: kept %d, deleted %d, missing %d', $directory, $counts['kept'], $counts['deleted'], $counts['missing']));
        }

        if ($dryRun) {
            $io->note('Dry run: nothing was deleted.');
        }

        if ($undeletable > 0) {
            $io->error(\sprintf('%d files could not be deleted.', $undeletable));

            return Command::FAILURE;
        }

        return Command::SUCCESS;
    }

    /** @return array<string, list<string>> directory => keys */
    private function keysInUse(): array
    {
        $keysInUse = [];

        foreach ($this->owners as $owner) {
            $directory = $owner->directory();

            // Each would see the other's files as orphans.
            if (isset($keysInUse[$directory])) {
                throw new \LogicException(\sprintf('Two owners claim the media directory "%s".', $directory));
            }

            $keysInUse[$directory] = $owner->keysInUse();
        }

        return $keysInUse;
    }
}
