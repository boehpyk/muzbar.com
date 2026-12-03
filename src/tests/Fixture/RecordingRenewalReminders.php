<?php

declare(strict_types=1);

namespace App\Tests\Fixture;

use App\Domain\Listing\Entity\Listing;
use App\Domain\Listing\Port\RenewalReminders;

/**
 * A `RenewalReminders` double: logs each `send()` (into `ObservedCategories`' ordered log when given,
 * so the lock state at the call is visible) and optionally throws, as a failing mailer would.
 */
final class RecordingRenewalReminders implements RenewalReminders
{
    /** @var list<string> */
    private array $sent = [];

    private function __construct(
        private readonly ?ObservedCategories $categories,
        private readonly bool $fails,
    ) {
    }

    public static function observedBy(ObservedCategories $categories): self
    {
        return new self($categories, false);
    }

    public static function failing(): self
    {
        return new self(null, true);
    }

    public function send(Listing $listing): void
    {
        $this->categories?->record('send');

        if ($this->fails) {
            throw new \RuntimeException('The mail port is down.');
        }

        $this->sent[] = $listing->id()->toString();
    }

    /**
     * @return list<string> listing ids reminded
     */
    public function sent(): array
    {
        return $this->sent;
    }
}
