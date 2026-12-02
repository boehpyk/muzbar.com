<?php

declare(strict_types=1);

namespace App\Tests\Integration\Listing;

use App\Application\Listing\Command\AnswerEnquiry;
use App\Application\Listing\Command\ReportEnquiry;
use App\Application\Listing\Command\SendEnquiry;
use App\Application\Listing\Handler\AnswerEnquiryHandler;
use App\Application\Listing\Handler\ReportEnquiryHandler;
use App\Application\Listing\Handler\SendEnquiryHandler;
use App\Domain\Identity\Entity\User;
use App\Domain\Listing\Entity\Listing;
use App\Domain\Listing\Exception\CannotEnquireAboutOwnListing;
use App\Domain\Listing\Exception\EnquiryAlreadyAnswered;
use App\Domain\Listing\Exception\EnquiryNotFound;
use App\Domain\Listing\Exception\InvalidBuyerId;
use App\Domain\Listing\Exception\InvalidMessageText;
use App\Domain\Listing\Exception\ListingNotFound;
use App\Domain\Listing\Exception\ListingNotPublished;
use App\Domain\Listing\Exception\NotTheSeller;
use App\Tests\Factory\CategoryFactory;
use App\Tests\Factory\ListingFactory;
use App\Tests\Factory\UserFactory;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Bundle\FrameworkBundle\Test\MailerAssertionsTrait;
use Symfony\Component\Uid\Uuid;

/**
 * seller-contact-relay's three handlers against the real database, without HTTP: the door the
 * controller's own pre-checks can hide. `SendEnquiryHandler` must refuse a link by itself (the
 * controller parses the text first, so only a call here can tell whether the handler does — AC-31 (y)),
 * and `AnswerEnquiryHandler` must not.
 */
final class EnquiryHandlersTest extends KernelTestCase
{
    use MailerAssertionsTrait;

    private Connection $db;
    private User $ann;
    private User $bob;
    private Listing $published;
    private SendEnquiryHandler $send;
    private AnswerEnquiryHandler $answer;
    private ReportEnquiryHandler $report;

    protected function setUp(): void
    {
        self::bootKernel();
        $db = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $db);
        $this->db = $db;
        $send = self::getContainer()->get(SendEnquiryHandler::class);
        $answer = self::getContainer()->get(AnswerEnquiryHandler::class);
        $report = self::getContainer()->get(ReportEnquiryHandler::class);
        self::assertInstanceOf(SendEnquiryHandler::class, $send);
        self::assertInstanceOf(AnswerEnquiryHandler::class, $answer);
        self::assertInstanceOf(ReportEnquiryHandler::class, $report);
        [$this->send, $this->answer, $this->report] = [$send, $answer, $report];

        $this->ann = UserFactory::new()->verified()->create();
        $this->bob = UserFactory::new()->verified()->create();
        $this->published = ListingFactory::new()->soldBy($this->ann)->inCategory(CategoryFactory::createOne())->published()->create();
    }

    private function enquiries(): int
    {
        $count = $this->db->fetchOne('SELECT count(*) FROM listing_enquiry');
        self::assertIsInt($count);

        return $count;
    }

    /** Bob enquires about the published listing through the handler; returns the enquiry id. */
    private function enquired(): string
    {
        ($this->send)(new SendEnquiry($this->published->id()->toString(), $this->bob->id()->toString(), 'Is it still available?'));
        $id = $this->db->fetchOne('SELECT id FROM listing_enquiry');
        self::assertIsString($id);

        return $id;
    }

    // ---------------------------------------------------------------- SendEnquiryHandler

    public function testSendingSavesTheEnquiryAndRelaysOneMailToTheSeller(): void
    {
        ($this->send)(new SendEnquiry($this->published->id()->toString(), $this->bob->id()->toString(), 'Is it still available?'));

        self::assertSame(1, $this->enquiries());
        self::assertEmailCount(1);
    }

    public function testTheSendHandlerRefusesALinkItself(): void
    {
        try {
            ($this->send)(new SendEnquiry($this->published->id()->toString(), $this->bob->id()->toString(), 'Photos at example.com?'));
            self::fail('Expected InvalidMessageText.');
        } catch (InvalidMessageText $e) {
            self::assertSame("Links aren't allowed in a first message.", $e->getMessage());
        }

        self::assertSame(0, $this->enquiries());
        self::assertEmailCount(0);
    }

    public function testTheSendHandlerParsesTheTextBeforeLoadingAnyListing(): void
    {
        $this->expectException(InvalidMessageText::class);

        ($this->send)(new SendEnquiry(Uuid::v7()->toRfc4122(), $this->bob->id()->toString(), "Hi\0"));
    }

    public function testSendingAboutADraftIsRefusedAndWritesNothing(): void
    {
        $draft = ListingFactory::new()->soldBy($this->ann)->inCategory(CategoryFactory::createOne())->create();

        try {
            ($this->send)(new SendEnquiry($draft->id()->toString(), $this->bob->id()->toString(), 'Hello'));
            self::fail('Expected ListingNotPublished.');
        } catch (ListingNotPublished) {
            self::assertSame(0, $this->enquiries());
            self::assertEmailCount(0);
        }
    }

    /** listing-expiry AC-5 / mutation (o): the controller's `findPublished()` hides this from HTTP tests. */
    public function testSendingAboutAnExpiredListingIsRefusedAndWritesNothing(): void
    {
        $expired = ListingFactory::new()->soldBy($this->ann)->inCategory(CategoryFactory::createOne())->published(ListingFactory::defaultPublishedAt()->modify('-31 days'))->create();
        self::assertSame('published', $this->db->fetchOne('SELECT status FROM listing_listing WHERE id = ?', [$expired->id()->toString()]));

        try {
            ($this->send)(new SendEnquiry($expired->id()->toString(), $this->bob->id()->toString(), 'Hello'));
            self::fail('Expected ListingNotPublished.');
        } catch (ListingNotPublished) {
            self::assertSame(0, $this->enquiries());
            self::assertEmailCount(0);
        }
    }

    public function testTheOwnListingRefusalDoesNotMaskTheExpiredOneForTheSeller(): void
    {
        $expired = ListingFactory::new()->soldBy($this->ann)->inCategory(CategoryFactory::createOne())->published(ListingFactory::defaultPublishedAt()->modify('-31 days'))->create();

        $this->expectException(ListingNotPublished::class);

        ($this->send)(new SendEnquiry($expired->id()->toString(), $this->ann->id()->toString(), 'Hello'));
    }

    // ---------------------------------------------------------------- listing-expiry AC-13

    public function testAnEnquirySentWhileLiveCanStillBeAnsweredAndReportedAfterTheListingExpires(): void
    {
        $id = $this->enquired();
        // Time passes: the listing's expiry moves into the past.
        $this->db->executeStatement("UPDATE listing_listing SET expires_at = now() - interval '1 day' WHERE id = ?", [$this->published->id()->toString()]);

        ($this->report)(new ReportEnquiry($id, $this->ann->id()->toString()));
        ($this->answer)(new AnswerEnquiry($id, $this->ann->id()->toString(), 'Yes, still here.'));

        self::assertNotNull($this->db->fetchOne('SELECT answered_at FROM listing_enquiry WHERE id = ?', [$id]));
        self::assertNotNull($this->db->fetchOne('SELECT reported_at FROM listing_enquiry WHERE id = ?', [$id]));
        self::assertEmailCount(2, message: 'The enquiry mail and the answer mail.');
    }

    public function testTheSellerCannotEnquireAboutTheirOwnListingAndNothingIsWritten(): void
    {
        try {
            ($this->send)(new SendEnquiry($this->published->id()->toString(), $this->ann->id()->toString(), 'Hello'));
            self::fail('Expected CannotEnquireAboutOwnListing.');
        } catch (CannotEnquireAboutOwnListing) {
            self::assertSame(0, $this->enquiries());
        }
    }

    public function testAnUnknownOrMalformedListingIsNotFound(): void
    {
        foreach ([Uuid::v7()->toRfc4122(), 'not-a-uuid'] as $id) {
            try {
                ($this->send)(new SendEnquiry($id, $this->bob->id()->toString(), 'Hello'));
                self::fail('Expected ListingNotFound for '.$id);
            } catch (ListingNotFound) {
                self::assertSame(0, $this->enquiries());
            }
        }
    }

    public function testAMalformedBuyerIdIsRefused(): void
    {
        $this->expectException(InvalidBuyerId::class);

        ($this->send)(new SendEnquiry($this->published->id()->toString(), 'not-a-uuid', 'Hello'));
    }

    // ---------------------------------------------------------------- AnswerEnquiryHandler

    public function testTheAnswerHandlerAcceptsALinkBecauseAnAnswerIsExempt(): void
    {
        $id = $this->enquired();

        ($this->answer)(new AnswerEnquiry($id, $this->ann->id()->toString(), 'More photos: https://ann-guitars.example/p'));

        self::assertNotNull($this->db->fetchOne('SELECT answered_at FROM listing_enquiry WHERE id = ?', [$id]));
        self::assertEmailCount(2, message: 'The enquiry mail and the answer mail.');
        $answer = self::getMailerMessage(1);
        self::assertInstanceOf(\Symfony\Component\Mime\Email::class, $answer);
        self::assertStringContainsString('https://ann-guitars.example/p', (string) $answer->getTextBody());
    }

    public function testTheAnswerHandlerParsesTheTextBeforeLoadingAnyEnquiry(): void
    {
        $this->expectException(InvalidMessageText::class);

        ($this->answer)(new AnswerEnquiry(Uuid::v7()->toRfc4122(), $this->ann->id()->toString(), "Hi\0"));
    }

    public function testAnotherMemberAnsweringIsRefusedSendsNothingAndLeavesItUnanswered(): void
    {
        $id = $this->enquired();

        try {
            ($this->answer)(new AnswerEnquiry($id, $this->bob->id()->toString(), 'I am not the seller'));
            self::fail('Expected NotTheSeller.');
        } catch (NotTheSeller) {
            self::assertNull($this->db->fetchOne('SELECT answered_at FROM listing_enquiry WHERE id = ?', [$id]));
        }
    }

    public function testASecondAnswerIsRefused(): void
    {
        $id = $this->enquired();
        ($this->answer)(new AnswerEnquiry($id, $this->ann->id()->toString(), 'Yes.'));

        $this->expectException(EnquiryAlreadyAnswered::class);

        ($this->answer)(new AnswerEnquiry($id, $this->ann->id()->toString(), 'Again.'));
    }

    public function testAnUnknownOrMalformedEnquiryIsNotFoundForAnAnswerAndAReport(): void
    {
        foreach ([Uuid::v7()->toRfc4122(), 'not-a-uuid'] as $id) {
            try {
                ($this->answer)(new AnswerEnquiry($id, $this->ann->id()->toString(), 'Yes.'));
                self::fail('Expected EnquiryNotFound for '.$id);
            } catch (EnquiryNotFound) {
                // expected
            }

            try {
                ($this->report)(new ReportEnquiry($id, $this->ann->id()->toString()));
                self::fail('Expected EnquiryNotFound for '.$id);
            } catch (EnquiryNotFound) {
                // expected
            }
        }
    }

    // ---------------------------------------------------------------- ReportEnquiryHandler

    public function testReportingRecordsTheFactAndIsIdempotent(): void
    {
        $id = $this->enquired();
        ($this->report)(new ReportEnquiry($id, $this->ann->id()->toString()));
        $this->db->executeStatement("UPDATE listing_enquiry SET reported_at = '2026-12-01 09:00:00+00' WHERE id = ?", [$id]);
        $first = $this->db->fetchOne('SELECT reported_at FROM listing_enquiry WHERE id = ?', [$id]);

        ($this->report)(new ReportEnquiry($id, $this->ann->id()->toString()));

        self::assertSame($first, $this->db->fetchOne('SELECT reported_at FROM listing_enquiry WHERE id = ?', [$id]));
        self::assertNull($this->db->fetchOne('SELECT answered_at FROM listing_enquiry WHERE id = ?', [$id]));
    }

    public function testAnotherMemberReportingIsRefusedAndNothingIsWritten(): void
    {
        $id = $this->enquired();

        try {
            ($this->report)(new ReportEnquiry($id, $this->bob->id()->toString()));
            self::fail('Expected NotTheSeller.');
        } catch (NotTheSeller) {
            self::assertNull($this->db->fetchOne('SELECT reported_at FROM listing_enquiry WHERE id = ?', [$id]));
        }
    }
}
