<?php

declare(strict_types=1);

namespace App\Tests\Integration\Identity;

use App\Application\Identity\Command\EraseUser;
use App\Application\Identity\Handler\EraseUserHandler;
use App\Application\Notification\Command\MatchSearchAlerts;
use App\Domain\Identity\Entity\User;
use App\Domain\Identity\Port\PersonalDataHolder;
use App\Domain\Identity\Port\QueuedMail;
use App\Domain\Identity\Port\UserRepository;
use App\Domain\Identity\ValueObject\Email;
use App\Domain\Identity\ValueObject\UserId;
use App\Domain\Listing\Entity\Listing;
use App\Domain\Listing\Port\Categories;
use App\Domain\Listing\Port\EnquiryRepository;
use App\Domain\Listing\ValueObject\BuyerId;
use App\Domain\Listing\ValueObject\MessageText;
use App\Infrastructure\Identity\Integration\RelayForListing;
use App\Infrastructure\Identity\Persistence\Dbal\DbalQueuedMail;
use App\Infrastructure\Listing\Integration\ListingPersonalData;
use App\Tests\Factory\AttributeFactory;
use App\Tests\Factory\CategoryFactory;
use App\Tests\Factory\DirectoryFactory;
use App\Tests\Factory\EmailVerificationRequestFactory;
use App\Tests\Factory\ListingFactory;
use App\Tests\Factory\PasswordResetRequestFactory;
use App\Tests\Factory\UserFactory;
use App\Tests\Fixture\ObservedCategories;
use App\Tests\Fixture\QueryRecordingStatement;
use App\Tests\Support\QueuesRealMail;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Test\KernelTestCase;
use Symfony\Component\Mailer\Envelope;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email as Mail;
use Symfony\Component\Mime\RawMessage;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Uid\Uuid;

/**
 * identity-erasure AC-4, AC-5, AC-5a, AC-8, AC-9: **what "erased" means**. Ann has a row in every
 * table that can be about a person, as seller and as buyer; after the erase no row of any table in the
 * schema names her, her listings or her enquiries.
 *
 * The scan alone would be vacuous for a table added later — the fixture has no row in it — so every
 * table must also be classified: found holding Ann beforehand, or listed in `HOLDS_NO_PERSON`.
 *
 * WHEN THIS FAILS ON YOUR NEW TABLE: if it can hold anything about a person, delete it in its context's
 * `PersonalDataHolder` and give Ann a row below. Only otherwise add it to the list.
 */
final class ErasureCompletenessTest extends KernelTestCase
{
    use QueuesRealMail;

    private const array HOLDS_NO_PERSON = [
        'catalog_attribute', 'catalog_attribute_option', 'catalog_category', // the admin's schema
        'doctrine_migration_versions',
        'editorial_article', // no author column, on purpose (ADR-0041)
    ];

    private Connection $db;
    private User $ann;
    private User $bob;
    private User $xann;
    private string $othersEnquiry;
    /** @var list<string> ids that are Ann's: her account, listings and enquiries */
    private array $annsIds;
    /** @var array<string, int> what must survive, by description */
    private array $othersBefore;

    protected function setUp(): void
    {
        self::bootKernel();
        $this->db = $this->service(Connection::class);

        $this->ann = UserFactory::createOne(['email' => Email::fromString('ann@example.com')]);
        $this->bob = UserFactory::createOne(['email' => Email::fromString('bob@example.com')]);
        $this->xann = UserFactory::createOne(['email' => Email::fromString('xann@example.com')]);

        $category = CategoryFactory::createOne();
        $leftHanded = AttributeFactory::new()->inCategory($category)->coded('left-handed')->boolean()->create();
        $new = static fn (User $seller): ListingFactory => ListingFactory::new()->soldBy($seller)->inCategory($category)->withValues([$leftHanded->id()->toString() => 'yes']);
        $anns = $new($this->ann)->published()->create();
        $annsDraft = $new($this->ann)->create();
        $annsWithdrawn = $new($this->ann)->withdrawn()->create();
        $bobs = $new($this->bob)->published()->create();

        $enquiries = [
            $this->enquire($anns, $this->bob),   // about Ann as seller: her address is the answer's Reply-To
            $this->enquire($bobs, $this->ann),   // written by Ann, queued to Bob
        ];
        $this->othersEnquiry = $this->enquire($bobs, $this->xann); // about neither
        foreach (['async', 'failed'] as $transport) {
            // Not a mail, but it shares the table and carries the seller's id.
            $this->queueMessage(new MatchSearchAlerts($anns->id()->toString(), $this->ann->id()->toString()), $transport);
            $this->queueMessage(new MatchSearchAlerts($bobs->id()->toString(), $this->bob->id()->toString()), $transport);
        }

        foreach ([$this->ann, $this->bob, $this->xann] as $user) {
            $id = $user->id()->toString();
            EmailVerificationRequestFactory::createOne(['userId' => $user->id()]);
            PasswordResetRequestFactory::createOne(['userId' => $user->id()]);
            DirectoryFactory::new()->ownedBy($id)->withRoomCount(1)->create();
            $this->db->insert('listing_seller_profile', ['seller_id' => $id, 'telegram' => 'some_handle', 'phone_shown' => 'false', 'telegram_shown' => 'true']);
            $this->db->insert('notification_search_alert', ['id' => Uuid::v7()->toRfc4122(), 'subscriber_id' => $id, 'criteria' => '{"q":"jazz"}', 'criteria_key' => str_repeat('a', 64), 'created_at' => '2026-12-01 10:00:00+00']);
            $this->db->insert('notification_alert_notice', ['subscriber_id' => $id, 'listing_id' => Uuid::v7()->toRfc4122(), 'noticed_at' => '2026-12-01 10:00:00+00']);
            $this->db->insert('prelaunch_signup', ['email' => $user->email()->toString(), 'locale' => 'en', 'created_at' => '2026-07-01 10:00:00+00']);
            $this->queue($this->mailTo($user->email()->toString()));
            $this->queue($this->mailTo($user->email()->toString()), 'failed');
        }

        $this->annsIds = [$this->ann->id()->toString(), $anns->id()->toString(), $annsDraft->id()->toString(), $annsWithdrawn->id()->toString(), ...$enquiries];
        $this->othersBefore = $this->othersRows();
        self::assertNotContains(0, $this->othersBefore);
    }

    public function testNoRowOfAnyTableNamesTheErasedPersonAndEveryTableIsClassified(): void
    {
        $holding = $this->tablesNamingAnn();
        $unclassified = array_diff($this->allTables(), $holding, self::HOLDS_NO_PERSON);
        self::assertSame([], array_values($unclassified), 'Does this table hold anything about a person? See the class docblock.');
        self::assertSame([], array_values(array_intersect($holding, self::HOLDS_NO_PERSON)));

        $this->erase();

        self::assertSame([], $this->tablesNamingAnn());
        self::assertSame($this->othersBefore, $this->othersRows(), 'Somebody else lost data.');
    }

    public function testAFailureAnywhereKeepsTheAccountAndARetryFinishes(): void
    {
        $real = $this->handlerParts();
        $steps = \count($real) + 1;

        for ($failAt = 0; $failAt < $steps; ++$failAt) {
            $holders = $real;
            array_splice($holders, $failAt, 0, [new class implements PersonalDataHolder {
                public function eraseAllOf(UserId $person): void
                {
                    throw new \RuntimeException('down');
                }
            }]);
            try {
                (new EraseUserHandler($this->service(UserRepository::class), $holders, new DbalQueuedMail($this->db)))($this->command());
                self::fail('The failure was swallowed.');
            } catch (\RuntimeException $e) {
                self::assertSame('down', $e->getMessage());
            }
            self::assertSame(1, $this->db->fetchOne('SELECT count(*) FROM identity_user WHERE id = ?', [$this->ann->id()->toString()]));
            self::assertSame(1, $this->db->fetchOne('SELECT count(*) FROM identity_password_reset_request WHERE user_id = ?', [$this->ann->id()->toString()]));
        }

        $this->erase();
        self::assertSame([], $this->tablesNamingAnn());
    }

    public function testAFailingQueueAlsoKeepsTheAccount(): void
    {
        $queue = new class implements QueuedMail {
            public function discardNaming(Email $address): void
            {
                throw new \RuntimeException('queue down');
            }

            public function discardMentioning(string ...$ids): void
            {
            }
        };

        try {
            (new EraseUserHandler($this->service(UserRepository::class), $this->handlerParts(), $queue))($this->command());
            self::fail('The failure was swallowed.');
        } catch (\RuntimeException $e) {
            self::assertSame('queue down', $e->getMessage());
        }

        self::assertSame(1, $this->db->fetchOne('SELECT count(*) FROM identity_user WHERE id = ?', [$this->ann->id()->toString()]));
    }

    public function testTheAccountIsTheLastRowDeletedAndEveryRowGoesBeforeWhatItIsFoundThrough(): void
    {
        $pdo = $this->db->getNativeConnection();
        self::assertInstanceOf(\PDO::class, $pdo);
        QueryRecordingStatement::install($pdo);
        try {
            $this->erase();
        } finally {
            $sql = QueryRecordingStatement::uninstall($pdo);
        }

        $deleted = [];
        foreach ($sql as $statement) {
            if (1 === preg_match('/^\s*DELETE FROM (\w+)/', $statement, $m)) {
                $deleted[] = $m[1];
            }
        }
        $at = static fn (string $table): int => (int) array_search($table, $deleted, true);

        self::assertSame('identity_user', $deleted[\count($deleted) - 1]);
        self::assertLessThan($at('listing_listing'), $at('listing_attribute_value'));
        self::assertLessThan($at('listing_enquiry'), $at('messenger_messages'), 'The relay mail is found by enquiry id.');
        self::assertSame(['identity_email_verification_request', 'identity_password_reset_request', 'identity_user'], \array_slice($deleted, -3));
    }

    public function testListingDeletesEverythingInsideHoldSteady(): void
    {
        $categories = new ObservedCategories($this->service(Categories::class));
        $queue = new class($categories) implements QueuedMail {
            public function __construct(private readonly ObservedCategories $categories)
            {
            }

            public function discardNaming(Email $address): void
            {
            }

            public function discardMentioning(string ...$ids): void
            {
                $this->categories->record('discardMentioning');
            }
        };
        $before = $this->annsListingRows();
        self::assertNotContains(0, $before);
        $skipping = $this->createStub(Categories::class); // `holdSteady()` runs nothing

        (new ListingPersonalData($this->db, $skipping, $queue))->eraseAllOf($this->ann->id());
        self::assertSame($before, $this->annsListingRows(), 'Something is deleted outside the closure.');
        self::assertSame([], $categories->calls());

        (new ListingPersonalData($this->db, $categories, $queue))->eraseAllOf($this->ann->id());
        self::assertSame([['discardMentioning', true]], $categories->calls());
        self::assertSame(1, $categories->entries());
        self::assertSame([0, 0, 0, 0], $this->annsListingRows());
    }

    // ---------------------------------------------------------------- helpers

    /** @return list<int> everything `ListingPersonalData` deletes itself, one count per table */
    private function annsListingRows(): array
    {
        return array_map(fn (string $sql): int => $this->rowCount($sql, ['id' => $this->ann->id()->toString()]), [
            'SELECT count(*) FROM listing_enquiry WHERE :id IN (seller_id, buyer_id)',
            'SELECT count(*) FROM listing_attribute_value v JOIN listing_listing l ON l.id = v.listing_id WHERE l.seller_id = :id',
            'SELECT count(*) FROM listing_seller_profile WHERE seller_id = :id',
            'SELECT count(*) FROM listing_listing WHERE seller_id = :id',
        ]);
    }

    private function command(): EraseUser
    {
        return new EraseUser($this->ann->id()->toString(), ' ANN@example.com ');
    }

    private function erase(): void
    {
        ($this->service(EraseUserHandler::class))($this->command());
    }

    /** @return list<PersonalDataHolder> the holders the container collects by tag */
    private function handlerParts(): array
    {
        $holders = (new \ReflectionProperty(EraseUserHandler::class, 'holders'))->getValue($this->service(EraseUserHandler::class));
        self::assertIsIterable($holders);
        $list = [];
        foreach ($holders as $holder) {
            self::assertInstanceOf(PersonalDataHolder::class, $holder);
            $list[] = $holder;
        }
        self::assertCount(3, $list);

        return $list;
    }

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

    /** @return list<string> */
    private function allTables(): array
    {
        /** @var list<string> $tables */
        $tables = $this->db->fetchFirstColumn("SELECT table_name FROM information_schema.tables WHERE table_schema = 'public' AND table_type = 'BASE TABLE' ORDER BY 1");
        self::assertNotSame([], $tables);

        return $tables;
    }

    /**
     * Every column of every row, as text: one of Ann's ids, or her address not preceded by another
     * address character (`xann@` is somebody else).
     *
     * @return list<string>
     */
    private function tablesNamingAnn(): array
    {
        $pattern = '(^|[^a-z0-9._%+-])ann@example\.com|'.implode('|', $this->annsIds);

        return array_values(array_filter($this->allTables(), fn (string $table): bool => true === $this->db->fetchOne(
            \sprintf('SELECT EXISTS (SELECT 1 FROM "%s" t WHERE t::text ~* :pattern)', $table),
            ['pattern' => $pattern],
        )));
    }

    /** @return array<string, int> */
    private function othersRows(): array
    {
        $counts = [];
        foreach ([$this->bob, $this->xann] as $user) {
            foreach ([
                'SELECT count(*) FROM identity_user WHERE id = :id',
                'SELECT count(*) FROM identity_email_verification_request WHERE user_id = :id',
                'SELECT count(*) FROM identity_password_reset_request WHERE user_id = :id',
                'SELECT count(*) FROM directory_service_provider WHERE owner_id = :id',
                'SELECT count(*) FROM listing_seller_profile WHERE seller_id = :id',
                'SELECT count(*) FROM notification_search_alert WHERE subscriber_id = :id',
                'SELECT count(*) FROM notification_alert_notice WHERE subscriber_id = :id',
            ] as $sql) {
                $counts[$user->email()->toString().' '.$sql] = $this->rowCount($sql, ['id' => $user->id()->toString()]);
            }
            $counts[$user->email()->toString().' signup'] = $this->rowCount('SELECT count(*) FROM prelaunch_signup WHERE email = :e', ['e' => $user->email()->toString()]);
        }
        $bob = ['id' => $this->bob->id()->toString()];
        $counts['listings'] = $this->rowCount('SELECT count(*) FROM listing_listing WHERE seller_id = :id', $bob);
        $counts['values'] = $this->rowCount('SELECT count(*) FROM listing_attribute_value v JOIN listing_listing l ON l.id = v.listing_id WHERE l.seller_id = :id', $bob);
        $counts['search text'] = $this->rowCount('SELECT count(*) FROM search_listing_text t JOIN listing_listing l ON l.id = t.listing_id WHERE l.seller_id = :id', $bob);
        $counts['their enquiry'] = $this->rowCount('SELECT count(*) FROM listing_enquiry WHERE buyer_id = :id', ['id' => $this->xann->id()->toString()]);
        // Plain mail to xann and the answer they got; the enquiry they wrote names only Bob, so it is found by id.
        $counts['mail naming xann'] = $this->rowCount("SELECT count(*) FROM messenger_messages WHERE body LIKE '%\"xann@example.com%'", []);
        $counts['mail about their enquiry'] = $this->rowCount("SELECT count(*) FROM messenger_messages WHERE body LIKE '%' || :id || '%'", ['id' => $this->othersEnquiry]);
        $counts['plain mail to bob'] = $this->rowCount("SELECT count(*) FROM messenger_messages WHERE body LIKE '%\"bob@example.com%' AND body LIKE '%Hello.%'", []);
        $counts["matching bob's listing"] = $this->rowCount("SELECT count(*) FROM messenger_messages WHERE body LIKE '%MatchSearchAlerts%' AND body LIKE '%' || :id || '%'", $bob);

        return $counts;
    }

    /** @param array<string, string> $parameters */
    private function rowCount(string $sql, array $parameters): int
    {
        $count = $this->db->fetchOne($sql, $parameters);
        self::assertIsInt($count);

        return $count;
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function service(string $class): object
    {
        $service = self::getContainer()->get($class);
        self::assertInstanceOf($class, $service);

        return $service;
    }
}
