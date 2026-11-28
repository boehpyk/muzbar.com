<?php

declare(strict_types=1);

namespace App\Domain\Listing\Exception;

/**
 * L-18: a contact channel can be shown only if it holds a handle. `channel()` names the field the
 * HTTP layer puts the message on.
 */
final class ContactChannelEmpty extends \DomainException
{
    /** @param 'phone'|'telegram' $channel */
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

    /** @return 'phone'|'telegram' */
    public function channel(): string
    {
        return $this->channel;
    }
}
