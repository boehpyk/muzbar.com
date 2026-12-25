<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Domain\Identity\Entity\User;
use App\Domain\Identity\Port\UserRepository;
use App\Domain\Listing\Entity\Listing;
use App\Domain\Listing\Port\EnquiryRepository;
use App\Domain\Listing\ValueObject\BuyerId;
use App\Domain\Listing\ValueObject\MessageText;
use App\Infrastructure\Identity\Integration\RelayForListing;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email as Mail;
use Symfony\Component\Mime\RawMessage;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;

/** An enquiry with its waiting mail. For a kernel test with `QueuesRealMail` and `service()`. */
trait QueuesEnquiryMail
{
    /** Saves the enquiry and queues both of its mails exactly as `RelayForListing` composes them. */
    private function enquire(Listing $listing, User $buyer): string
    {
        $repository = $this->service(EnquiryRepository::class);
        $enquiry = $listing->enquire($repository->nextIdentity(), BuyerId::fromString($buyer->id()->toString()), new \DateTimeImmutable('@'.time()));
        $repository->save($enquiry);

        $queue = function (Mail $mail): void {
            $this->queue($mail);
            $this->queue($mail, 'failed');
        };
        $mailer = new class($queue) implements MailerInterface {
            /** @param \Closure(Mail): void $queue */
            public function __construct(private readonly \Closure $queue)
            {
            }

            public function send(RawMessage $message, ?Envelope $envelope = null): void
            {
                if (!$message instanceof Mail) {
                    throw new \LogicException('Not an Email.');
                }
                ($this->queue)($message);
            }
        };
        $relay = new RelayForListing($this->service(UserRepository::class), $mailer, $this->service(UrlGeneratorInterface::class));
        $relay->forwardEnquiry($enquiry, $listing->title(), MessageText::firstMessage('Is it still available?'));
        $relay->forwardAnswer($enquiry, $listing->title(), MessageText::fromString('Yes.'));

        return $enquiry->id()->toString();
    }
}
