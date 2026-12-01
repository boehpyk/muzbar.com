<?php

declare(strict_types=1);

namespace App\Tests\Fixture;

use App\Domain\Listing\Entity\Enquiry;
use App\Domain\Listing\Port\Relay;
use App\Domain\Listing\ValueObject\ListingTitle;
use App\Domain\Listing\ValueObject\MessageText;

/**
 * A `Relay` that delegates to the real adapter until `fail()` is called and again after `recover()` —
 * so one test can show both halves of plan D6 ("a failed relay leaves `answered_at` NULL, and a retry
 * once the adapter is back succeeds") without a kernel reboot.
 *
 * Bound over the **concrete** `RelayForListing` service id with `disableReboot()` (CLAUDE.md): the
 * handlers' constructors were wired to that id at compile time, not to the `Relay` alias. It must be
 * swapped in before anything initialises that service (a built handler keeps its relay, and
 * `TestContainer::set()` refuses an initialised id — so the real adapter is built by hand).
 */
final class FlakyRelay implements Relay
{
    private bool $failing = false;

    public function __construct(private readonly Relay $real)
    {
    }

    public function fail(): void
    {
        $this->failing = true;
    }

    public function recover(): void
    {
        $this->failing = false;
    }

    public function forwardEnquiry(Enquiry $enquiry, ListingTitle $title, MessageText $text): void
    {
        if ($this->failing) {
            throw new \RuntimeException('Simulated relay failure (test double).');
        }

        $this->real->forwardEnquiry($enquiry, $title, $text);
    }

    public function forwardAnswer(Enquiry $enquiry, ListingTitle $title, MessageText $text): void
    {
        if ($this->failing) {
            throw new \RuntimeException('Simulated relay failure (test double).');
        }

        $this->real->forwardAnswer($enquiry, $title, $text);
    }
}
