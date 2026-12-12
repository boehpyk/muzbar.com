<?php

declare(strict_types=1);

namespace App\Tests\Support;

use App\Application\Catalog\Command\ArchiveAttribute;
use App\Application\Catalog\Command\ArchiveAttributeOption;
use App\Application\Catalog\Command\DeleteAttribute;
use App\Application\Catalog\Command\DeleteCategory;
use App\Application\Catalog\Command\EditCategory;
use App\Application\Catalog\Command\RemoveAttributeOption;
use App\Application\Catalog\Command\RestoreAttributeOption;
use App\Application\Catalog\Handler\ArchiveAttributeHandler;
use App\Application\Catalog\Handler\ArchiveAttributeOptionHandler;
use App\Application\Catalog\Handler\DeleteAttributeHandler;
use App\Application\Catalog\Handler\DeleteCategoryHandler;
use App\Application\Catalog\Handler\EditCategoryHandler;
use App\Application\Catalog\Handler\RemoveAttributeOptionHandler;
use App\Application\Catalog\Handler\RestoreAttributeOptionHandler;
use App\Application\Notification\Command\SubscribeToSearch;
use App\Application\Notification\Handler\SubscribeToSearchHandler;
use App\Domain\Catalog\Entity\Attribute;
use App\Domain\Catalog\Entity\Category;
use App\Domain\Catalog\ValueObject\CategoryName;
use App\Domain\Catalog\ValueObject\CategorySlug;
use App\Domain\Catalog\ValueObject\NumberRules;
use App\Domain\Catalog\ValueObject\Unit;
use App\Domain\Identity\Entity\User;
use App\Tests\Factory\AttributeFactory;
use App\Tests\Factory\CategoryFactory;
use App\Tests\Factory\ListingFactory;
use App\Tests\Fixture\MovableClock;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\DomCrawler\Crawler;

/**
 * search-alert-subscribe's fixture (feature-spec §Acceptance criteria): category **Guitars › Basses**
 * (leaf) and a second root **Keys**; **Body wood** (choice Alder, Ash) on Guitars, so inherited by
 * Basses; **Brand** (choice Fender, Squier), **Left-handed** (boolean) and **Strings** (number, unit
 * `strings`) on Basses; one published listing in Basses (Squier, 4 strings, 300 EUR); **Ann** and
 * **Bob**, verified members. **Q0** is the 0-result query *Basses · Brand: Fender · Strings 5–6 ·
 * price EUR ≤ 800 · q "jazz"*. Every Catalog change a test makes goes through the real handlers.
 *
 * For a `WebTestCase` using `ClearsRateLimiters` and `RegistersAUserWithKnownCredentials`.
 */
trait BuildsTheAlertFixture
{
    private const string PASSWORD = 'a-correct-password-1';

    private KernelBrowser $client;
    private MovableClock $clock;
    private Connection $db;
    private User $ann;
    private User $bob;
    private Category $guitars;
    private Category $basses;
    private Category $keys;
    private Attribute $bodyWood;
    private Attribute $brand;
    private Attribute $leftHanded;
    private Attribute $strings;

    private function buildTheAlertFixture(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->clock = MovableClock::install(self::getContainer());
        $this->clearRateLimiterPool();
        $db = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $db);
        $this->db = $db;

        $this->ann = $this->registerUserWithKnownCredentials('ann@example.test', self::PASSWORD, verified: true);
        $this->bob = $this->registerUserWithKnownCredentials('bob@example.test', self::PASSWORD, verified: true);

        $this->guitars = CategoryFactory::createOne(['name' => CategoryName::fromString('Guitars'), 'slug' => CategorySlug::fromString('guitars')]);
        $this->basses = CategoryFactory::new(['name' => CategoryName::fromString('Basses'), 'slug' => CategorySlug::fromString('basses')])->childOf($this->guitars)->create();
        $this->keys = CategoryFactory::createOne(['name' => CategoryName::fromString('Keys'), 'slug' => CategorySlug::fromString('keys')]);

        $this->bodyWood = AttributeFactory::new()->inCategory($this->guitars)->coded('body-wood')->labelled('Body wood')->choice(['Alder', 'Ash'])->create();
        $this->brand = AttributeFactory::new()->inCategory($this->basses)->coded('brand')->labelled('Brand')->choice(['Fender', 'Squier'])->create();
        $this->leftHanded = AttributeFactory::new()->inCategory($this->basses)->coded('left-handed')->labelled('Left-handed')->boolean()->create();
        $this->strings = AttributeFactory::new()->inCategory($this->basses)->coded('strings')->labelled('Strings')->number(NumberRules::of(Unit::fromString('strings'), null, null))->create();

        ListingFactory::new()->inCategory($this->basses)->withValues([
            $this->brand->id()->toString() => $this->option($this->brand, 'Squier'),
            $this->strings->id()->toString() => '4',
        ])->pricedAt('300.00')->published()->create();
    }

    // ---------------------------------------------------------------- ids and queries

    private function option(Attribute $attribute, string $label): string
    {
        $id = $this->db->fetchOne('SELECT id FROM catalog_attribute_option WHERE attribute_id = ? AND label = ?', [$attribute->id()->toString(), $label]);
        self::assertIsString($id, 'No option '.$label);

        return $id;
    }

    /**
     * @return array<string, mixed> Q0, as the browse URL spells it
     */
    private function q0(): array
    {
        return [
            'category' => $this->basses->id()->toString(),
            'f' => [$this->brand->id()->toString() => [$this->option($this->brand, 'Fender')]],
            'r' => [$this->strings->id()->toString() => ['min' => '5', 'max' => '6']],
            'price' => ['currency' => 'EUR', 'max' => '800'],
            'q' => 'jazz',
        ];
    }

    /**
     * @param array<string, mixed> $query
     */
    private function browse(array $query): Crawler
    {
        return $this->client->request('GET', '/browse?'.http_build_query($query));
    }

    /**
     * @return array<int|string, mixed> the decoded query string of a link
     */
    private function queryOf(string $href): array
    {
        parse_str((string) parse_url(html_entity_decode($href), \PHP_URL_QUERY), $query);

        return $query;
    }

    // ---------------------------------------------------------------- who is signed in

    private function signInAs(User $user): void
    {
        $this->client->getCookieJar()->clear();
        $crawler = $this->client->request('GET', '/login');
        $token = $crawler->filter('input[name="_csrf_token"]')->attr('value');
        self::assertNotNull($token);
        $this->client->request('POST', '/login', [
            '_username' => $user->email()->toString(),
            '_password' => self::PASSWORD,
            '_csrf_token' => $token,
        ]);
        self::assertResponseRedirects();
    }

    // ---------------------------------------------------------------- alerts

    /**
     * Subscribes `$subscriber` to `$query` through the handler (no HTTP), the way a form post would.
     *
     * @param array<string, mixed> $query
     */
    private function holdAlert(User $subscriber, array $query): string
    {
        $handler = self::getContainer()->get(SubscribeToSearchHandler::class);
        self::assertInstanceOf(SubscribeToSearchHandler::class, $handler);
        $f = $query['f'] ?? [];
        $r = $query['r'] ?? [];
        $price = $query['price'] ?? [];
        $near = $query['near'] ?? [];
        self::assertIsArray($f);
        self::assertIsArray($near);
        self::assertIsArray($r);
        self::assertIsArray($price);
        $category = $query['category'] ?? null;
        $text = $query['q'] ?? null;
        $handler(new SubscribeToSearch($subscriber->id()->toString(), \is_string($category) ? $category : null, $f, $r, $price, \is_string($text) ? $text : null, $near));

        $id = $this->db->fetchOne('SELECT id FROM notification_search_alert WHERE subscriber_id = ? ORDER BY created_at DESC, id DESC LIMIT 1', [$subscriber->id()->toString()]);
        self::assertIsString($id);

        return $id;
    }

    private function alertCount(?User $of = null): int
    {
        $count = null === $of
            ? $this->db->fetchOne('SELECT count(*) FROM notification_search_alert')
            : $this->db->fetchOne('SELECT count(*) FROM notification_search_alert WHERE subscriber_id = ?', [$of->id()->toString()]);
        self::assertIsInt($count);

        return $count;
    }

    // ---------------------------------------------------------------- Catalog changes, through the real handlers

    /**
     * @template T of object
     *
     * @param class-string<T> $class
     *
     * @return T
     */
    private function handler(string $class): object
    {
        $handler = self::getContainer()->get($class);
        self::assertInstanceOf($class, $handler);

        return $handler;
    }

    private function archiveOption(Attribute $attribute, string $label): void
    {
        $this->handler(ArchiveAttributeOptionHandler::class)(new ArchiveAttributeOption($attribute->id()->toString(), $this->option($attribute, $label)));
    }

    private function restoreOption(Attribute $attribute, string $label): void
    {
        $this->handler(RestoreAttributeOptionHandler::class)(new RestoreAttributeOption($attribute->id()->toString(), $this->option($attribute, $label)));
    }

    private function removeOption(Attribute $attribute, string $label): void
    {
        $this->handler(RemoveAttributeOptionHandler::class)(new RemoveAttributeOption($attribute->id()->toString(), $this->option($attribute, $label)));
    }

    private function archiveAttribute(Attribute $attribute): void
    {
        $this->handler(ArchiveAttributeHandler::class)(new ArchiveAttribute($attribute->id()->toString()));
    }

    private function deleteAttribute(Attribute $attribute): void
    {
        $this->handler(DeleteAttributeHandler::class)(new DeleteAttribute($attribute->id()->toString()));
    }

    private function deleteCategory(Category $category): void
    {
        $this->handler(DeleteCategoryHandler::class)(new DeleteCategory($category->id()->toString()));
    }

    private function move(Category $category, Category $under): void
    {
        $this->handler(EditCategoryHandler::class)(new EditCategory($category->id()->toString(), $category->name()->toString(), $category->slug()->toString(), $under->id()->toString()));
    }
}
