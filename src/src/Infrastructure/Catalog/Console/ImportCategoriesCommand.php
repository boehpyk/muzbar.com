<?php

declare(strict_types=1);

namespace App\Infrastructure\Catalog\Console;

use App\Application\Catalog\Command\CreateCategory;
use App\Application\Catalog\Handler\CreateCategoryHandler;
use App\Domain\Catalog\ValueObject\CategorySlug;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Loads a reviewed category tree from a CSV through the ordinary handler. `legacy_id` and
 * `parent_id` only link rows of the file to each other; they are not stored. `import` rows count,
 * `drop` rows do not.
 *
 * Safe to re-run: a category with the same slug under the same parent is the same category and is
 * left as it is, name included. It never renames, moves or deletes.
 *
 * One transaction around every create: the whole tree or nothing. So `--dry-run` is the real run,
 * rolled back, and meets every rule the real one does.
 */
#[AsCommand(
    name: 'muzbar:catalog:import-categories',
    description: 'Imports a reviewed category tree from a CSV (legacy_id, parent_id, name, slug, action).',
)]
final class ImportCategoriesCommand extends Command
{
    private const array COLUMNS = ['legacy_id', 'parent_id', 'name', 'slug', 'action'];

    public function __construct(
        private readonly Connection $connection,
        private readonly CreateCategoryHandler $createCategory,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('file', InputArgument::REQUIRED, 'Path to the UTF-8 CSV')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Do everything, then roll it back')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $file = $input->getArgument('file');
        \assert(\is_string($file));
        $dryRun = (bool) $input->getOption('dry-run');

        try {
            $rows = $this->read($file);
            $this->connection->beginTransaction();
            try {
                $added = $this->import($rows);
            } catch (\Throwable $e) {
                $this->connection->rollBack();

                throw $e;
            }
        } catch (\DomainException $e) {
            $io->error([$e->getMessage(), 'Nothing was written.']);

            return Command::FAILURE;
        }
        // Outside the `try`: rolling back after a failed commit would throw over the real error.
        $dryRun ? $this->connection->rollBack() : $this->connection->commit();

        $io->listing($added);
        $io->success(\sprintf(
            '%s%d categories in the file: %d added, %d already there.',
            $dryRun ? '[dry run] ' : '',
            \count($rows),
            \count($added),
            \count($rows) - \count($added),
        ));

        return Command::SUCCESS;
    }

    /**
     * Parents before children, whatever the file's order.
     *
     * @param array<string, array<string, string>> $rows by legacy id
     *
     * @return list<string> the paths added
     */
    private function import(array $rows): array
    {
        $ids = $paths = $added = [];
        while ([] !== $rows) {
            $left = \count($rows);
            foreach ($rows as $legacyId => $row) {
                $parent = $row['parent_id'];
                if ('' !== $parent && !isset($ids[$parent])) {
                    continue;
                }

                $parentId = '' === $parent ? null : $ids[$parent];
                $paths[$legacyId] = ('' === $parent ? '' : $paths[$parent].' > ').$row['name'];
                try {
                    $id = $this->connection->fetchOne(
                        'SELECT id FROM catalog_category WHERE slug = :slug AND parent_id IS NOT DISTINCT FROM :parent',
                        ['slug' => CategorySlug::fromString($row['slug'])->toString(), 'parent' => $parentId],
                    );
                    if (!\is_string($id)) {
                        $id = ($this->createCategory)(new CreateCategory($row['name'], $row['slug'], $parentId))->toString();
                        $added[] = $paths[$legacyId];
                    } elseif (\in_array($id, $ids, true)) {
                        // Two rows of one file, not a re-run: the second would vanish without a word.
                        throw new \DomainException('Another row has the same parent and slug.');
                    }
                } catch (\DomainException $e) {
                    throw new \DomainException(\sprintf('%s (legacy_id %s): %s', $paths[$legacyId], $legacyId, $e->getMessage()), previous: $e);
                }

                $ids[$legacyId] = $id;
                unset($rows[$legacyId]);
            }

            if (\count($rows) === $left) {
                throw new \DomainException(\sprintf('The parent is missing, dropped or circular for legacy_id %s.', implode(', ', array_keys($rows))));
            }
        }

        return $added;
    }

    /**
     * @return array<string, array<string, string>> the `import` rows by legacy id
     */
    private function read(string $file): array
    {
        $handle = is_file($file) ? fopen($file, 'r') : false;
        if (false === $handle) {
            throw new \DomainException(\sprintf('Cannot read "%s".', $file));
        }

        // No escape character, as in ImportBrandsCommand: PHP's default backslash is not CSV.
        $header = fgetcsv($handle, escape: '') ?: [];
        $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) ($header[0] ?? ''));
        $at = array_flip(array_map(strval(...), $header));
        if ([] !== $missing = array_diff(self::COLUMNS, array_keys($at))) {
            throw new \DomainException(\sprintf('The header lacks: %s.', implode(', ', $missing)));
        }

        $rows = $seen = [];
        for ($line = 2; false !== $cells = fgetcsv($handle, escape: ''); ++$line) {
            if ([null] === $cells) {
                continue;
            }
            // An unclosed quote swallows every following row into one cell, without an error.
            if (str_contains(implode('', $cells), "\n")) {
                throw new \DomainException(\sprintf('Row %d: a cell contains a line break (an unclosed quote?).', $line));
            }

            $row = [];
            foreach (self::COLUMNS as $column) {
                // The name is indented in the file.
                $row[$column] = trim((string) ($cells[$at[$column]] ?? ''));
            }
            if ('' === $row['legacy_id'] || isset($seen[$row['legacy_id']])) {
                throw new \DomainException(\sprintf('Row %d: legacy_id is empty or repeated.', $line));
            }
            $seen[$row['legacy_id']] = true;

            if ('import' === $row['action']) {
                $rows[$row['legacy_id']] = $row;
            } elseif ('drop' !== $row['action']) {
                throw new \DomainException(\sprintf('Row %d: unknown action "%s".', $line, $row['action']));
            }
        }
        fclose($handle);

        if ([] === $rows) {
            throw new \DomainException('No row to import.');
        }

        return $rows;
    }
}
