<?php

declare(strict_types=1);

namespace App\Tests\Unit\Domain\Listing\Entity;

use App\Domain\Listing\Entity\SellerProfile;
use App\Domain\Listing\Exception\ContactChannelEmpty;
use App\Domain\Listing\ValueObject\PhoneNumber;
use App\Domain\Listing\ValueObject\SellerId;
use App\Domain\Listing\ValueObject\TelegramHandle;
use PHPUnit\Framework\TestCase;

/** seller-contact-handles AC-6 (L-18) and AC-7 (store without showing). */
final class SellerProfileTest extends TestCase
{
    private const string ANN = '0193a000-0000-7000-8000-000000000001';

    private function profile(): SellerProfile
    {
        return SellerProfile::start(SellerId::fromString(self::ANN));
    }

    private function phone(string $input = '+46 70 123 45 67'): PhoneNumber
    {
        return PhoneNumber::fromInput($input);
    }

    private function telegram(string $input = 'bassmax'): TelegramHandle
    {
        return TelegramHandle::fromInput($input);
    }

    public function testAStartedProfileHoldsNothingAndShowsNothing(): void
    {
        $profile = $this->profile();

        self::assertTrue($profile->sellerId()->equals(SellerId::fromString(self::ANN)));
        self::assertNull($profile->phone());
        self::assertNull($profile->telegram());
        self::assertFalse($profile->showsPhone());
        self::assertFalse($profile->showsTelegram());
    }

    public function testShowingAPhoneThatIsNotHeldIsRefusedAsThePhoneChannel(): void
    {
        try {
            $this->profile()->changeContacts(null, true, $this->telegram(), false);
            self::fail('Expected ContactChannelEmpty.');
        } catch (ContactChannelEmpty $e) {
            self::assertSame('phone', $e->channel());
            self::assertSame('Enter a phone number to show it.', $e->getMessage());
        }
    }

    public function testShowingATelegramHandleThatIsNotHeldIsRefusedAsTheTelegramChannel(): void
    {
        try {
            $this->profile()->changeContacts($this->phone(), false, null, true);
            self::fail('Expected ContactChannelEmpty.');
        } catch (ContactChannelEmpty $e) {
            self::assertSame('telegram', $e->channel());
            self::assertSame('Enter a Telegram username to show it.', $e->getMessage());
        }
    }

    public function testWhenBothChannelsAreWrongThePhoneOneIsReported(): void
    {
        try {
            $this->profile()->changeContacts(null, true, null, true);
            self::fail('Expected ContactChannelEmpty.');
        } catch (ContactChannelEmpty $e) {
            self::assertSame('phone', $e->channel());
        }
    }

    public function testARefusalLeavesAProfileWithValuesExactlyAsItWas(): void
    {
        $profile = $this->profile();
        $profile->changeContacts($this->phone(), true, $this->telegram(), true);

        try {
            // The Telegram half is the bad one; a check-after-assign would already have replaced the phone.
            $profile->changeContacts($this->phone('+12025550123'), false, null, true);
            self::fail('Expected ContactChannelEmpty.');
        } catch (ContactChannelEmpty) {
        }

        self::assertSame('+46701234567', $profile->phone()?->toString());
        self::assertTrue($profile->showsPhone());
        self::assertSame('bassmax', $profile->telegram()?->toString());
        self::assertTrue($profile->showsTelegram());
    }

    public function testARefusalLeavesAFreshProfileEmpty(): void
    {
        $profile = $this->profile();

        try {
            $profile->changeContacts($this->phone(), true, null, true);
            self::fail('Expected ContactChannelEmpty.');
        } catch (ContactChannelEmpty) {
        }

        self::assertNull($profile->phone());
        self::assertFalse($profile->showsPhone());
        self::assertNull($profile->telegram());
        self::assertFalse($profile->showsTelegram());
    }

    public function testHandlesCanBeStoredWithoutBeingShown(): void
    {
        $profile = $this->profile();

        $profile->changeContacts($this->phone(), false, $this->telegram(), false);

        self::assertSame('+46701234567', $profile->phone()?->toString());
        self::assertSame('bassmax', $profile->telegram()?->toString());
        self::assertFalse($profile->showsPhone());
        self::assertFalse($profile->showsTelegram());
    }

    public function testTickingLaterShowsTheStoredHandlesWithoutReEnteringThem(): void
    {
        $profile = $this->profile();
        $profile->changeContacts($this->phone(), false, $this->telegram(), false);

        $profile->changeContacts($profile->phone(), true, $profile->telegram(), true);

        self::assertTrue($profile->showsPhone());
        self::assertTrue($profile->showsTelegram());
        self::assertSame('+46701234567', $profile->phone()?->toString());
    }

    public function testAChangedHandleTakesTheShownFlagGivenInTheSameCall(): void
    {
        $profile = $this->profile();
        $profile->changeContacts($this->phone(), true, $this->telegram(), true);

        $profile->changeContacts($this->phone('+12025550123'), false, $this->telegram('other_one'), true);

        self::assertSame('+12025550123', $profile->phone()?->toString());
        self::assertFalse($profile->showsPhone());
        self::assertSame('other_one', $profile->telegram()?->toString());
        self::assertTrue($profile->showsTelegram());
    }

    public function testClearingAHandleWhileUntickingItEmptiesThatChannel(): void
    {
        $profile = $this->profile();
        $profile->changeContacts($this->phone(), true, $this->telegram(), true);

        $profile->changeContacts($this->phone(), true, null, false);

        self::assertNull($profile->telegram());
        self::assertFalse($profile->showsTelegram());
        self::assertTrue($profile->showsPhone());
    }
}
