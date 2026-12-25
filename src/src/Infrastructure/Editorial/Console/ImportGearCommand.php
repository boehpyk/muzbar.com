<?php

declare(strict_types=1);

namespace App\Infrastructure\Editorial\Console;

use App\Application\Editorial\Command\AddGearBrand;
use App\Application\Editorial\Command\AddGearModel;
use App\Application\Editorial\Handler\AddGearBrandHandler;
use App\Application\Editorial\Handler\AddGearModelHandler;
use App\Domain\Editorial\ValueObject\GearName;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Loads the reviewed gear list (`brand`, `model`, `action`; a blank model is the brand alone) through
 * the ordinary handlers. One transaction: the whole file or nothing, and `--dry-run` is the real run
 * rolled back (`ImportCategoriesCommand`'s shape). Safe to re-run: a name already there under its
 * match key is skipped and keeps its stored spelling.
 */
#[AsCommand(
    name: 'muzbar:editorial:import-gear',
    description: 'Imports the reviewed brand and model list from a CSV (brand, model, action).',
)]
final class ImportGearCommand extends Command
{
    private const array COLUMNS = ['brand', 'model', 'action'];

    public function __construct(
        private readonly Connection $connection,
        private readonly EntityManagerInterface $entityManager,
        private readonly AddGearBrandHandler $addBrand,
        private readonly AddGearModelHandler $addModel,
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
            $gear = $this->read($file);
            $this->connection->beginTransaction();
            try {
                [$brands, $models] = $this->import($gear);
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

        $io->success(\sprintf(
            '%s%d brands and %d models in the file: %d brands and %d models added.',
            $dryRun ? '[dry run] ' : '',
            \count($gear),
            array_sum(array_map(static fn (array $brand): int => \count($brand['models']), $gear)),
            $brands,
            $models,
        ));

        return Command::SUCCESS;
    }

    /**
     * @param array<string, array{name: string, models: array<string, string>}> $gear
     *
     * @return array{int, int} brands and models added
     */
    private function import(array $gear): array
    {
        /** @var array<string, string> $brandIds match key => id */
        $brandIds = $this->connection->fetchAllKeyValue('SELECT match_key, id FROM editorial_gear_brand');
        $existing = [];
        /** @var array{brand_id: string, match_key: string} $row */
        foreach ($this->connection->iterateAssociative('SELECT brand_id, match_key FROM editorial_gear_model') as $row) {
            $existing[$row['brand_id']][$row['match_key']] = true;
        }

        $brands = $models = 0;
        foreach ($gear as $key => $brand) {
            $brandId = $brandIds[$key] ?? null;
            if (null === $brandId) {
                $brandId = ($this->addBrand)(new AddGearBrand($brand['name']));
                ++$brands;
            }

            foreach (array_diff_key($brand['models'], $existing[$brandId] ?? []) as $model) {
                ($this->addModel)(new AddGearModel($brandId, $model));
                ++$models;
            }
            // Thousands of flushes over one growing identity map get slower with every row.
            $this->entityManager->clear();
        }

        return [$brands, $models];
    }

    /**
     * The `import` rows by match key; of two spellings of one name, the first in the file wins.
     *
     * @return array<string, array{name: string, models: array<string, string>}>
     */
    private function read(string $file): array
    {
        $handle = is_file($file) ? fopen($file, 'r') : false;
        if (false === $handle) {
            throw new \DomainException(\sprintf('Cannot read "%s".', $file));
        }

        // Past the BOM first: after one, `fgetcsv` would keep the quotes of a quoted first cell.
        if ("\xEF\xBB\xBF" !== fread($handle, 3)) {
            rewind($handle);
        }

        // No escape character, as in ImportBrandsCommand: PHP's default backslash is not CSV.
        $header = fgetcsv($handle, escape: '') ?: [];
        $at = array_flip(array_map(strval(...), $header));
        if ([] !== $missing = array_diff(self::COLUMNS, array_keys($at))) {
            throw new \DomainException(\sprintf('The header lacks: %s.', implode(', ', $missing)));
        }

        $gear = [];
        for ($line = 2; false !== $cells = fgetcsv($handle, escape: ''); ++$line) {
            if ([null] === $cells) {
                continue;
            }
            // An unclosed quote swallows every following row into one cell, without an error.
            if (str_contains(implode('', $cells), "\n")) {
                throw new \DomainException(\sprintf('Row %d: a cell contains a line break (an unclosed quote?).', $line));
            }

            [$brand, $model, $action] = array_map(static fn (string $column): string => (string) ($cells[$at[$column]] ?? ''), self::COLUMNS);
            if ('drop' === $action) {
                continue;
            }
            if ('import' !== $action) {
                throw new \DomainException(\sprintf('Row %d: unknown action "%s".', $line, $action));
            }

            try {
                $brandName = GearName::fromString($brand);
                $modelName = '' === $model ? null : GearName::fromString($model);
            } catch (\DomainException $e) {
                throw new \DomainException(\sprintf('Row %d: %s', $line, $e->getMessage()), previous: $e);
            }

            $key = $brandName->key()->toString();
            $gear[$key] ??= ['name' => $brandName->toString(), 'models' => []];
            if (null !== $modelName) {
                $gear[$key]['models'][$modelName->key()->toString()] ??= $modelName->toString();
            }
        }
        fclose($handle);

        if ([] === $gear) {
            throw new \DomainException('No row to import.');
        }

        return $gear;
    }
}
