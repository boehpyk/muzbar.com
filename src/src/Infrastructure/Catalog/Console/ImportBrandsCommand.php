<?php

declare(strict_types=1);

namespace App\Infrastructure\Catalog\Console;

use App\Application\Catalog\Command\AddAttributeOption;
use App\Application\Catalog\Command\DefineAttribute;
use App\Application\Catalog\Handler\AddAttributeOptionHandler;
use App\Application\Catalog\Handler\DefineAttributeHandler;
use App\Domain\Catalog\Exception\AttributeCodeAlreadyTaken;
use App\Domain\Catalog\Exception\InvalidAttributeLabel;
use App\Domain\Catalog\ValueObject\AttributeLabel;
use App\Domain\Catalog\ValueObject\AttributeType;
use Doctrine\DBAL\Connection;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;

/**
 * Loads a reviewed brand CSV into the optional `brand` choice attribute of one **root** category,
 * through the ordinary handlers. Only the columns `label` and `action` matter: `import` and `merge`
 * rows count, `drop` rows do not, and several rows with one label are one brand (C-17's key).
 *
 * Safe to re-run: the first run defines the attribute with every brand, a later one adds only what
 * is missing. It never removes, relabels or restores an option, and leaves the attribute's `required`
 * flag as the admin set it. Any bad row refuses the whole file before the first write.
 */
#[AsCommand(
    name: 'muzbar:catalog:import-brands',
    description: 'Imports a reviewed brand CSV (label, action) as the Brand options of a root category.',
)]
final class ImportBrandsCommand extends Command
{
    /** gear-reference finds the attribute by this code. */
    private const string CODE = 'brand';

    public function __construct(
        private readonly Connection $connection,
        private readonly DefineAttributeHandler $defineAttribute,
        private readonly AddAttributeOptionHandler $addOption,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addArgument('category', InputArgument::REQUIRED, 'Slug of the root category, e.g. "instruments"')
            ->addArgument('file', InputArgument::REQUIRED, 'Path to the UTF-8 CSV')
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Report only; write nothing (does not check for a subcategory with its own brand)')
        ;
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $io = new SymfonyStyle($input, $output);
        $slug = $input->getArgument('category');
        $file = $input->getArgument('file');
        \assert(\is_string($slug) && \is_string($file));

        $categoryId = $this->connection->fetchOne(
            'SELECT id FROM catalog_category WHERE parent_id IS NULL AND slug = :slug',
            ['slug' => $slug],
        );
        if (!\is_string($categoryId)) {
            $io->error(\sprintf('No root category with slug "%s".', $slug));

            return Command::FAILURE;
        }

        [$labels, $errors] = $this->read($file);
        if ([] === $labels && [] === $errors) {
            $errors[] = 'No row to import.';
        }
        if ([] !== $errors) {
            $io->error([...$errors, 'Nothing was written.']);

            return Command::FAILURE;
        }

        /** @var array{id: string, type: string, archived_at: ?string}|false $attribute */
        $attribute = $this->connection->fetchAssociative(
            'SELECT id, type, archived_at FROM catalog_attribute WHERE category_id = :category AND code = :code',
            ['category' => $categoryId, 'code' => self::CODE],
        );
        if (false !== $attribute && (AttributeType::Choice->value !== $attribute['type'] || null !== $attribute['archived_at'])) {
            $io->error(\sprintf('The existing "%s" attribute is archived or is not a choice. Nothing was written.', self::CODE));

            return Command::FAILURE;
        }

        // Archived options included: their labels stay reserved (C-29), so they are not missing.
        $existing = false === $attribute ? [] : $this->connection->fetchAllKeyValue(
            'SELECT label_key, id FROM catalog_attribute_option WHERE attribute_id = :attribute',
            ['attribute' => $attribute['id']],
        );
        $missing = array_diff_key($labels, $existing);

        if (!$input->getOption('dry-run') && [] !== $missing) {
            if (false === $attribute) {
                try {
                    ($this->defineAttribute)(new DefineAttribute($categoryId, AttributeType::Choice->value, 'Brand', self::CODE, false, optionLabels: array_values($missing)));
                } catch (AttributeCodeAlreadyTaken $e) {
                    // C-21: a descendant already defines `brand`.
                    $io->error([$e->getMessage(), 'Nothing was written.']);

                    return Command::FAILURE;
                }
            } else {
                foreach ($missing as $label) {
                    ($this->addOption)(new AddAttributeOption($attribute['id'], $label));
                }
            }
        }

        $io->success(\sprintf(
            '%s%d brands in the file: %d added, %d already there.',
            $input->getOption('dry-run') ? '[dry run] ' : '',
            \count($labels),
            \count($missing),
            \count($labels) - \count($missing),
        ));

        return Command::SUCCESS;
    }

    /**
     * @return array{array<string, string>, list<string>} the labels by their C-17 key, in the order
     *                                                    they should be listed, and the errors
     */
    private function read(string $file): array
    {
        $handle = is_file($file) ? fopen($file, 'r') : false;
        if (false === $handle) {
            return [[], [\sprintf('Cannot read "%s".', $file)]];
        }

        // No escape character: PHP's default backslash is not CSV: a cell ending in one would swallow the next.
        $header = fgetcsv($handle, escape: '') ?: [];
        $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) ($header[0] ?? ''));
        $labelAt = array_search('label', $header, true);
        $actionAt = array_search('action', $header, true);
        if (false === $labelAt || false === $actionAt) {
            fclose($handle);

            return [[], ['The header must name the columns "label" and "action".']];
        }

        $labels = $errors = [];
        for ($row = 2; false !== $cells = fgetcsv($handle, escape: ''); ++$row) {
            if ([null] === $cells) {
                continue;
            }
            // An unclosed quote swallows every following row into one cell, without an error.
            if (str_contains(implode('', $cells), "\n")) {
                $errors[] = \sprintf('Row %d: a cell contains a line break (an unclosed quote?).', $row);

                continue;
            }

            $action = trim((string) ($cells[$actionAt] ?? ''));
            if ('drop' === $action) {
                continue;
            }
            if (!\in_array($action, ['import', 'merge'], true)) {
                $errors[] = \sprintf('Row %d: unknown action "%s".', $row, $action);

                continue;
            }

            try {
                $label = AttributeLabel::fromString((string) ($cells[$labelAt] ?? ''));
            } catch (InvalidAttributeLabel $e) {
                $errors[] = \sprintf('Row %d: %s', $row, $e->getMessage());

                continue;
            }

            // Two spellings of one key: byte order puts capitals first, so the larger one is the
            // less shouted ("Tech 21" over "TECH 21"), whatever the row order. It also picks "fender"
            // over "Fender".
            $key = $label->key();
            $labels[$key] = max($label->toString(), $labels[$key] ?? '');
        }
        fclose($handle);

        // Options are listed in insertion order (C-19), so A–Z is decided here.
        ksort($labels, \SORT_STRING);

        return [$labels, $errors];
    }
}
