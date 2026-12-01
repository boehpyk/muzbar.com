<?php

declare(strict_types=1);

namespace App\Domain\Listing\Exception;

use App\Domain\Listing\ValueObject\MessageText;

/**
 * The messages are the failure contract's sentences, shown to the member as is. None echoes the
 * input: a message is private text, and an exception message reaches logs (plan D9).
 */
final class InvalidMessageText extends \DomainException
{
    public static function blank(): self
    {
        return new self('Write a message.');
    }

    /** The count it names is the limit, never the input's length or content. */
    public static function tooLong(): self
    {
        return new self(\sprintf('Keep your message under %d characters.', MessageText::MAX_LENGTH));
    }

    public static function containsControlCharacters(): self
    {
        return new self("Your message contains characters we can't send. Remove them and try again.");
    }

    /** L-26: a first message contains no link (plan D14). */
    public static function containsLink(): self
    {
        return new self("Links aren't allowed in a first message.");
    }
}
