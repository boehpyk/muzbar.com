<?php

declare(strict_types=1);

namespace App\Infrastructure\Editorial\Form;

use App\Domain\Editorial\ValueObject\MatchKey;
use App\Domain\Editorial\ValueObject\Subjects;
use App\Infrastructure\Editorial\Persistence\Doctrine\DbalGear;

/**
 * The article form's "About" text, one subject per line: `Roland`, or `Roland > SH-200` (ADR-0045).
 * The syntax is this form's alone; the command carries ids. Names match by `MatchKey`, so any
 * spelling of a listed name will do. One statement each way, none for an empty field.
 */
final readonly class AboutLines
{
    private const string SEPARATOR = '>';

    public function __construct(
        private DbalGear $gear,
    ) {
    }

    /** The stored subjects under their current names. A deleted one is gone from the text, and so from the next save. */
    public function textOf(Subjects $subjects): string
    {
        return implode("\n", array_map(
            // A brand holding the separator would read back as brand and model; the key ignores a space.
            static fn (array $row): string => str_replace(self::SEPARATOR, ' ', $row['brand']).(null === $row['model'] ? '' : ' '.self::SEPARATOR.' '.$row['model']),
            $this->gear->subjectsOf($subjects),
        ));
    }

    /**
     * `unknown` holds the numbers, from 1, of the lines that name nothing in the list; blank lines are
     * skipped but counted.
     *
     * @return array{brandIds: list<string>, modelIds: list<string>, unknown: list<int>}
     */
    public function resolve(string $text): array
    {
        // A browser drops one newline right after <textarea>, so the refused text comes back without it:
        // count the lines as the admin will see them.
        $text = preg_replace('/^(?:\r\n|\r|\n)/', '', $text) ?? $text;

        $lines = [];
        foreach (preg_split('/\r\n|\r|\n/', $text) ?: [] as $i => $line) {
            if ('' === trim($line, " \t")) {
                continue;
            }

            $parts = explode(self::SEPARATOR, $line, 2);
            $lines[$i + 1] = [
                'brand' => MatchKey::of($parts[0])?->toString(),
                // `false`: no model asked for. Null: one was, but it has no key, so the line is unknown.
                'model' => isset($parts[1]) ? MatchKey::of($parts[1])?->toString() : false,
            ];
        }

        $gear = $this->gear->idsByKey(
            array_values(array_filter(array_column($lines, 'brand'), is_string(...))),
            array_values(array_filter(array_column($lines, 'model'), is_string(...))),
        );

        $resolved = ['brandIds' => [], 'modelIds' => [], 'unknown' => []];
        foreach ($lines as $number => ['brand' => $brand, 'model' => $model]) {
            $id = false === $model ? $gear['brands'][$brand ?? ''] ?? null : $gear['models'][$brand ?? ''][$model ?? ''] ?? null;

            if (null === $id) {
                $resolved['unknown'][] = $number;
            } else {
                $resolved[false === $model ? 'brandIds' : 'modelIds'][] = $id;
            }
        }

        return $resolved;
    }
}
