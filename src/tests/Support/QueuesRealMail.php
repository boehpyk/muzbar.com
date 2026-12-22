<?php

declare(strict_types=1);

namespace App\Tests\Support;

use Symfony\Component\Mailer\Messenger\SendEmailMessage;
use Symfony\Component\Messenger\Bridge\Doctrine\Transport\DoctrineTransport;
use Symfony\Component\Messenger\Envelope;
use Symfony\Component\Mime\Email;

/**
 * Puts mail into `messenger_messages` through the real Doctrine transports, so the stored body has
 * production's shape (the test env routes mail to `sync`). For a kernel test with `$this->db`.
 */
trait QueuesRealMail
{
    /** Returns the row's id. */
    private function queue(Email $mail, string $transport = 'async'): int
    {
        return $this->queueMessage(new SendEmailMessage($mail), $transport);
    }

    private function queueMessage(object $message, string $transport): int
    {
        $service = self::getContainer()->get('messenger.transport.'.$transport);
        self::assertInstanceOf(DoctrineTransport::class, $service);
        $service->send(new Envelope($message));
        $id = $this->db->fetchOne('SELECT max(id) FROM messenger_messages');
        self::assertIsInt($id);

        return $id;
    }

    private function mailTo(string $address): Email
    {
        return (new Email())->to($address)->subject('Hello')->text('Hello.');
    }

    /** @return list<mixed> */
    private function queuedIds(): array
    {
        return $this->db->fetchFirstColumn('SELECT id FROM messenger_messages ORDER BY id');
    }
}
