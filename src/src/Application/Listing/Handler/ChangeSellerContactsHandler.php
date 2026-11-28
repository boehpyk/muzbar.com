<?php

declare(strict_types=1);

namespace App\Application\Listing\Handler;

use App\Application\Listing\Command\ChangeSellerContacts;
use App\Domain\Listing\Entity\SellerProfile;
use App\Domain\Listing\Port\SellerProfileRepository;
use App\Domain\Listing\ValueObject\PhoneNumber;
use App\Domain\Listing\ValueObject\SellerId;
use App\Domain\Listing\ValueObject\TelegramHandle;

/**
 * Saves a seller's contact channels, creating the profile on the first save. Refusals come in the
 * failure contract's order — phone, then Telegram, then L-18 — and the first one wins. Each save
 * replaces all four values (last writer wins). No event (ADR-0029 decision 7).
 */
final readonly class ChangeSellerContactsHandler
{
    public function __construct(
        private SellerProfileRepository $profiles,
    ) {
    }

    /**
     * @throws \App\Domain\Listing\Exception\InvalidSellerId
     * @throws \App\Domain\Listing\Exception\InvalidPhoneNumber
     * @throws \App\Domain\Listing\Exception\InvalidTelegramHandle
     * @throws \App\Domain\Listing\Exception\ContactChannelEmpty   (L-18)
     */
    public function __invoke(ChangeSellerContacts $command): void
    {
        $seller = SellerId::fromString($command->sellerId);
        // Blank (after ASCII spaces only — `trim()`'s default list would eat "\0") is "no handle";
        // the value objects are never handed a blank string.
        $phone = '' === trim($command->phone, ' ') ? null : PhoneNumber::fromInput($command->phone);
        $telegram = '' === trim($command->telegram, ' ') ? null : TelegramHandle::fromInput($command->telegram);

        // Deliberately NOT inside `Categories::holdSteady()`, unlike every other Listing handler: the
        // tree lock keeps L-2's catalog fact true for writes of a `Listing`, and a profile reads no
        // catalog fact (ADR-0019, 2026-11-28 amendment; ADR-0029 decision 6). Two concurrent *first*
        // saves race on the primary key; the controller answers that with a 409 (plan D9).
        $profile = $this->profiles->find($seller) ?? SellerProfile::start($seller);
        $profile->changeContacts($phone, $command->showPhone, $telegram, $command->showTelegram);
        $this->profiles->save($profile);
    }
}
