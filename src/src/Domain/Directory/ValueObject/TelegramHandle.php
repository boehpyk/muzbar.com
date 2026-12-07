<?php

declare(strict_types=1);

namespace App\Domain\Directory\ValueObject;

use App\Domain\Directory\Exception\InvalidTelegramHandle;

/**
 * **Copied, not shared — ADR-0036 D6.** The twin is `App\Domain\Listing\ValueObject\TelegramHandle`;
 * a fix there is not a fix here, on purpose (two owners, rules that may diverge).
 *
 * A place's Telegram username ("bassmax"), stored without the `@` and with its case kept (Telegram
 * matches case-insensitively, but the owner chose "BassMax"). Telegram's public-username rule:
 * 5–32 letters, digits or underscores, starting with a letter, not ending with `_`, no `__`.
 *
 * Exactly **one** leading `@` is stripped (`str_starts_with` + `substr`, never `ltrim`, which would
 * accept "@@bassmax"). The same closed ASCII whitelist as {@see PhoneNumber} — no `/u`, `/D`,
 * `trim(' ')` — and for the same reasons (seller-contact-handles plan D8).
 *
 * A blank field is the caller's null (no username), never handed here.
 */
final readonly class TelegramHandle
{
    /** Also the width of the `telegram` column. */
    public const int MAX_LENGTH = 32;

    private function __construct(
        private string $value,
    ) {
    }

    /**
     * @throws InvalidTelegramHandle
     */
    public static function fromInput(string $raw): self
    {
        $name = trim($raw, ' ');

        if (str_starts_with($name, '@')) {
            $name = substr($name, 1);
        }

        if (1 !== preg_match('/^[A-Za-z](?:[A-Za-z0-9]|_(?!_)){3,30}[A-Za-z0-9]$/D', $name)) {
            throw InvalidTelegramHandle::create();
        }

        return new self($name);
    }

    public function equals(self $other): bool
    {
        return $this->value === $other->value;
    }

    public function toString(): string
    {
        return $this->value;
    }
}
