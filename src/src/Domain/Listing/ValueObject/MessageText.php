<?php

declare(strict_types=1);

namespace App\Domain\Listing\ValueObject;

use App\Domain\Listing\Exception\InvalidMessageText;

/**
 * The free text of an enquiry or an answer: 1–2000 characters after trimming, line breaks and tabs
 * allowed, no other control character, valid UTF-8 (plan D9). **Never stored** (D2): it travels from
 * the command to the `Relay` port and nowhere else — no column, no event, no log line.
 *
 * `ListingDescription`'s rule with three fixes: a minimum of one character; the trim list is spelled
 * out (`" \t\n\r"`) because PHP's default list also strips `\0` and `\x0B`, which would launder
 * `"Hi\0"` into `"Hi"` instead of refusing it (the ADR-0029 `trim(' ')` lesson); and the refusal is
 * checked before the length, on the whole input, so no control character is ever trimmed away.
 */
final readonly class MessageText
{
    public const int MAX_LENGTH = 2000;

    private function __construct(
        private string $value,
    ) {
    }

    /**
     * The answer's door: any well-formed text, links included.
     *
     * @throws InvalidMessageText
     */
    public static function fromString(string $raw): self
    {
        // `0 !==`, not `1 ===`: on invalid UTF-8 preg_match returns false, and that is a refusal too.
        if (0 !== preg_match('/[^\P{Cc}\t\n\r]/u', $raw)) {
            throw InvalidMessageText::containsControlCharacters();
        }

        $trimmed = trim($raw, " \t\n\r");

        if ('' === $trimmed) {
            throw InvalidMessageText::blank();
        }

        if (mb_strlen($trimmed) > self::MAX_LENGTH) {
            throw InvalidMessageText::tooLong();
        }

        return new self($trimmed);
    }

    public function toString(): string
    {
        return $this->value;
    }

    public function __toString(): string
    {
        return $this->value;
    }
}
