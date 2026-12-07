<?php

declare(strict_types=1);

namespace App\Domain\Directory\ValueObject;

use App\Domain\Directory\Exception\InvalidWebsiteUrl;

/**
 * A place's website ("https://soundgarage.se/book") — where musicians book (ADR-0036 decision 7).
 *
 * A closed ASCII whitelist, `/D`, no `/u` ({@see PhoneNumber}'s reasons):
 * - `trim(' ')`, never `trim()` (whose default list would launder "\0");
 * - no scheme typed (`soundgarage.se/book`) → `https://` is prepended and stored;
 * - then **http or https only** (any case), so `javascript:`, `data:` and every other scheme fail;
 * - a host of at least two dot-separated LDH labels (no leading or trailing hyphen, ≤ 63 each), the
 *   last alphabetic or punycode (`xn--…`) — so `localhost` and `soundgarage` fail;
 * - an optional `:port`; an optional path, query or fragment of RFC 3986 characters only — no
 *   whitespace, quotes, `<>`, `\` or control bytes;
 * - at most `MAX_LENGTH` bytes **after** the prefix.
 *
 * Ceiling: IDN hosts must be typed as punycode (`https://xn--bcher-kva.de`, not `bücher.de`).
 * Stored as validated, scheme case kept. Rendered only Twig-escaped, `rel="nofollow ugc noopener"`.
 *
 * A blank field is the caller's null (no website), never handed here.
 */
final readonly class WebsiteUrl
{
    /** Also the width of the `website` column. */
    public const int MAX_LENGTH = 200;

    private const string FORMAT = '~^https?://'
        .'(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)+'
        .'(?:[A-Za-z]{2,63}|xn--[A-Za-z0-9-]{1,59})'
        .'(?::[0-9]{1,5})?'
        .'(?:[/?#][A-Za-z0-9\-._\~:/?#\[\]@!$&\'()*+,;=%]*)?$~iD';

    private function __construct(
        private string $value,
    ) {
    }

    /**
     * @throws InvalidWebsiteUrl
     */
    public static function fromInput(string $raw): self
    {
        $url = trim($raw, ' ');

        if (1 !== preg_match('/^[A-Za-z][A-Za-z0-9+.-]*:/', $url)) {
            $url = 'https://'.$url;
        }

        if (\strlen($url) > self::MAX_LENGTH || 1 !== preg_match(self::FORMAT, $url)) {
            throw InvalidWebsiteUrl::create();
        }

        return new self($url);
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
