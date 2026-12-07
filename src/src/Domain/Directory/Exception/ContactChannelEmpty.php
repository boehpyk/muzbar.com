<?php

declare(strict_types=1);

namespace App\Domain\Directory\Exception;

/**
 * D-8: a contact channel can be shown only if it holds a handle. `channel()` names the field the
 * HTTP layer puts the message on.
 *
 * Copied, not shared — ADR-0036 D6; the twin is `App\Domain\Listing\Exception\ContactChannelEmpty`
 * (L-18), which has no website.
 */
final class ContactChannelEmpty extends \DomainException
{
    /** @param 'phone'|'telegram'|'website' $channel */
    private function __construct(
        string $message,
        private readonly string $channel,
    ) {
        parent::__construct($message);
    }

    public static function phone(): self
    {
        return new self('Enter a phone number to show it.', 'phone');
    }

    public static function telegram(): self
    {
        return new self('Enter a Telegram username to show it.', 'telegram');
    }

    public static function website(): self
    {
        return new self('Enter a web address to show it.', 'website');
    }

    /** @return 'phone'|'telegram'|'website' */
    public function channel(): string
    {
        return $this->channel;
    }
}
