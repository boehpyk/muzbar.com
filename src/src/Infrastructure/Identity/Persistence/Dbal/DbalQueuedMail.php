<?php

declare(strict_types=1);

namespace App\Infrastructure\Identity\Persistence\Dbal;

use App\Domain\Identity\Port\QueuedMail;
use App\Domain\Identity\ValueObject\Email;
use Doctrine\DBAL\Connection;

/**
 * Finds queued mail by its serialised content (ADR-0044 d.6), on every queue — `failed` is never
 * pruned, so a mail there would otherwise outlive the account for good.
 *
 * COUPLED TO MESSENGER'S `PhpSerializer`: a body is `addslashes(serialize($envelope))`, or base64 of
 * that when it is not valid UTF-8 (such a body does not end in `}`, which is how Messenger tells them
 * apart too). Changing the transport's serializer must change this class; `QueuedMailTest` writes
 * through the real transports, so it fails first.
 *
 * `strpos()`, not `LIKE`: an address may hold `_` and `%`, and here nothing needs escaping.
 *
 * ponytail: a sequential scan over the queue; fine for hundreds of rows.
 */
final readonly class DbalQueuedMail implements QueuedMail
{
    private const string BODY = "CASE WHEN right(body, 1) = '}' THEN body ELSE convert_from(decode(body, 'base64'), 'LATIN1') END";

    public function __construct(
        private Connection $connection,
    ) {
    }

    public function discardNaming(Email $address): void
    {
        $value = $address->toString();

        // The whole serialised string, length and quotes included, so `ann@` never matches `xann@`.
        // Slash-escaped like the body: the quotes always are, and an address may hold an apostrophe.
        $this->connection->executeStatement(
            'DELETE FROM messenger_messages WHERE strpos('.self::BODY.', :token) > 0',
            ['token' => addslashes(\sprintf('s:%d:"%s"', \strlen($value), $value))],
        );
    }

    public function discardMentioning(string ...$ids): void
    {
        if ([] === $ids) {
            return;
        }

        $this->connection->executeStatement(
            "DELETE FROM messenger_messages WHERE EXISTS (
                SELECT 1 FROM unnest(string_to_array(:ids, ',')) AS mentioned (id) WHERE strpos(".self::BODY.', mentioned.id) > 0
            )',
            ['ids' => implode(',', $ids)],
        );
    }
}
