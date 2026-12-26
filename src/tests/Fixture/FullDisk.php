<?php

declare(strict_types=1);

namespace App\Tests\Fixture;

/**
 * A stream wrapper `fulldisk://` that takes `$capacity` bytes in all and then writes nothing more —
 * the only way to make `file_put_contents()` come up short on demand.
 */
final class FullDisk
{
    /** @var resource|null */
    public $context;

    public static int $writes = 0;
    private static int $capacity = 0;
    /** @var array<string, int> path => bytes */
    private static array $files = [];
    private string $path = '';

    public static function mount(int $capacity): void
    {
        [self::$capacity, self::$files, self::$writes] = [$capacity, [], 0];
        stream_wrapper_register('fulldisk', self::class);
    }

    public static function unmount(): void
    {
        stream_wrapper_unregister('fulldisk');
    }

    /** @return list<string> */
    public static function files(): array
    {
        return array_keys(self::$files);
    }

    public function stream_open(string $path, string $mode, int $options, ?string &$openedPath): bool
    {
        $this->path = $path;
        self::$files[$path] = 0;
        ++self::$writes;

        return true;
    }

    public function stream_write(string $data): int
    {
        $taken = min(\strlen($data), self::$capacity);
        self::$capacity -= $taken;
        self::$files[$this->path] += $taken;

        return $taken;
    }

    public function stream_close(): void
    {
    }

    public function stream_flush(): bool
    {
        return true;
    }

    public function stream_metadata(string $path, int $option, mixed $value): bool
    {
        return true;
    }

    /** @return array<string, int>|false */
    public function url_stat(string $path, int $flags): array|false
    {
        if (isset(self::$files[$path])) {
            return ['mode' => 0o100644, 'size' => self::$files[$path]];
        }

        return str_ends_with($path, '.webp') ? false : ['mode' => 0o040755, 'size' => 0];
    }

    public function mkdir(string $path, int $mode, int $options): bool
    {
        return true;
    }

    public function unlink(string $path): bool
    {
        unset(self::$files[$path]);

        return true;
    }
}
