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

    /**
     * The last labels that make a `name.tld` token a link in a first message (L-26, plan D14). Left
     * out on purpose: TLDs that are common English words after a missing space (`to no it us by so
     * at is`). `me` stays (it is `t.me`); `co` stays (`.co.uk`).
     *
     * ponytail: catches the ordinary forms and the free Unicode tricks; not an arms race — the report
     * button (D15) is the backstop; widen the list or add a rule when reports show a pattern.
     */
    public const array LINK_TLDS = [
        'com', 'net', 'org', 'info', 'biz', 'io', 'co', 'me', 'app', 'dev', 'xyz', 'shop', 'site', 'online', 'store', 'top', 'link', 'click',
        'ru', 'ua', 'se', 'de', 'eu', 'uk', 'fr', 'pl', 'nl', 'fi', 'dk', 'cz', 'kz', 'su', 'ly', 'gl', 'cc', 'tv',
    ];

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

    /**
     * The enquiry's door: `fromString()` plus L-26 — a first message contains no link (plan D14).
     * The answer is exempt on purpose and uses `fromString()`: spam flows buyer → seller, and a
     * seller's link (their shop, more photos) is the most useful thing an answer can hold.
     *
     * The rules run on a **probe** — format characters (`\p{Cf}`: zero-width space/joiner, word
     * joiner, BOM, soft hyphen) removed, the full-width and ideographic full stops folded to `.`,
     * lower-cased — so the free Unicode tricks do not hide a link. The probe is only looked at: the
     * returned text is the trimmed input byte-for-byte (a family emoji keeps its ZWJs).
     *
     * @throws InvalidMessageText
     */
    public static function firstMessage(string $raw): self
    {
        $text = self::fromString($raw);
        $probe = preg_replace('/\p{Cf}/u', '', $text->value);

        // Unreachable — `fromString()` has proven the text valid UTF-8 — but fail closed, never open.
        if (null === $probe) {
            throw InvalidMessageText::containsControlCharacters();
        }

        $probe = mb_strtolower(str_replace(["\u{FF0E}", "\u{3002}", "\u{FF61}"], '.', $probe));

        if (
            0 !== preg_match('~[a-z][a-z0-9+.\-]*://~', $probe)
            || 0 !== preg_match('~(?<![\p{L}\p{N}])www\.~u', $probe)
            || 0 !== preg_match(
                '~(?<![\p{L}\p{N}_\-])(?:[\p{L}\p{N}](?:[\p{L}\p{N}\-]*[\p{L}\p{N}])?\.)+(?:'.implode('|', self::LINK_TLDS).')(?![\p{L}\p{N}_\-])~u',
                $probe,
            )
        ) {
            throw InvalidMessageText::containsLink();
        }

        return $text;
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
