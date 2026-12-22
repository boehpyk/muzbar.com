<?php

declare(strict_types=1);

namespace App\Tests\Integration\Identity;

use App\Domain\Identity\ValueObject\Email;
use App\Infrastructure\Identity\Persistence\Dbal\DbalQueuedMail;
use App\Tests\Support\QueuesRealMail;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;

/**
 * identity-erasure AC-5, AC-5a: which queued mail an erasure finds. Written through the real
 * transports, so a change of Messenger's serializer fails here and not silently in production.
 */
final class QueuedMailTest extends KernelTestCase
{
    use QueuesRealMail;

    private Connection $db;
    private DbalQueuedMail $queuedMail;

    protected function setUp(): void
    {
        self::bootKernel();
        $db = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $db);
        $this->db = $db;
        $this->queuedMail = new DbalQueuedMail($db);
    }

    public function testOnlyMailNamingExactlyThisAddressGoesFromBothQueues(): void
    {
        $this->queue($this->mailTo('ann@example.com'));
        $this->queue($this->mailTo('ann@example.com'), 'failed');
        $this->queue($this->mailTo('bob@example.com')->replyTo('ann@example.com'));
        $kept = [
            $this->queue($this->mailTo('xann@example.com')),
            $this->queue($this->mailTo('ann@example.com.au')),
            $this->queue($this->mailTo('bob@example.com'), 'failed'),
        ];

        $this->queuedMail->discardNaming(Email::fromString('ann@example.com'));

        self::assertSame($kept, $this->queuedIds());
    }

    public function testAnAddressWithAnApostropheOrAWildcardIsMatchedLiterally(): void
    {
        $this->queue($this->mailTo("o'brien@example.com"));
        $this->queue($this->mailTo('a_b%c@example.com'));
        $kept = $this->queue($this->mailTo('axbyc@example.com'));

        $this->queuedMail->discardNaming(Email::fromString("o'brien@example.com"));
        $this->queuedMail->discardNaming(Email::fromString('a_b%c@example.com'));

        self::assertSame([$kept], $this->queuedIds());
    }

    public function testABodyStoredAsBase64IsRead(): void
    {
        // Messenger base64-encodes a body that is not valid UTF-8.
        $this->queue($this->mailTo('ann@example.com')->text("caf\xE9"));
        $kept = $this->queue($this->mailTo('bob@example.com')->text("caf\xE9"));
        self::assertSame(0, $this->db->fetchOne("SELECT count(*) FROM messenger_messages WHERE body LIKE '%}'"), 'The fixture is not base64, so this proves nothing.');

        $this->queuedMail->discardNaming(Email::fromString('ann@example.com'));

        self::assertSame([$kept], $this->queuedIds());
    }

    public function testMailMentioningAnyOfTheIdsGoesAndNoIdsMeansNothing(): void
    {
        $one = '0193a000-0000-7000-8000-000000000001';
        $two = '0193a000-0000-7000-8000-000000000002';
        $this->queue($this->mailTo('bob@example.com')->text('https://muzbar.com/enquiries/'.$one));
        $this->queue($this->mailTo('bob@example.com')->text('https://muzbar.com/enquiries/'.$two), 'failed');
        $kept = $this->queue($this->mailTo('bob@example.com')->text('https://muzbar.com/enquiries/0193a000-0000-7000-8000-000000000003'));

        $this->queuedMail->discardMentioning();
        self::assertCount(3, $this->queuedIds());

        $this->queuedMail->discardMentioning($one, $two);
        self::assertSame([$kept], $this->queuedIds());
    }
}
