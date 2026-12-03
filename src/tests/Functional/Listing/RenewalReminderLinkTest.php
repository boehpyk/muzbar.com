<?php

declare(strict_types=1);

namespace App\Tests\Functional\Listing;

use App\Domain\Identity\Entity\User;
use App\Tests\Factory\CategoryFactory;
use App\Tests\Factory\ListingFactory;
use App\Tests\Support\ClearsRateLimiters;
use App\Tests\Support\RegistersAUserWithKnownCredentials;
use App\Tests\Support\SignsInThroughTheLoginForm;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * listing-renewal-reminder AC-10: the mail's one link, `/sell/drafts`, acts only through the
 * existing signed-in Renew POST. Signed out it is a redirect to the login that remembers it; no GET
 * of it (a mail scanner's prefetch included) changes a listing row. One `KernelBrowser`: the stashed
 * target lives in its session.
 */
final class RenewalReminderLinkTest extends WebTestCase
{
    use ClearsRateLimiters;
    use RegistersAUserWithKnownCredentials;
    use SignsInThroughTheLoginForm;

    private const string EMAIL = 'ann@example.test';
    private const string PASSWORD = 'a-correct-password-1';

    private KernelBrowser $client;
    private Connection $db;
    private User $ann;
    private string $listingId;

    protected function setUp(): void
    {
        $this->client = self::createClient();
        $this->clearRateLimiterPool();
        $db = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $db);
        $this->db = $db;
        $this->ann = $this->registerUserWithKnownCredentials(self::EMAIL, self::PASSWORD, verified: true);
        $this->listingId = ListingFactory::new()->inCategory(CategoryFactory::createOne())->soldBy($this->ann)->titled('Fender Precision V')
            ->published(ListingFactory::defaultPublishedAt()->modify('-27 days'))->create()->id()->toString();
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function rows(): array
    {
        return $this->db->fetchAllAssociative('SELECT * FROM listing_listing ORDER BY id');
    }

    public function testAnAnonymousGetRedirectsToLoginRemembersTheLinkAndChangesNothing(): void
    {
        $before = $this->rows();

        $this->client->request('GET', '/sell/drafts');

        self::assertResponseRedirects('http://localhost/login', 302);
        // The firewall stores the absolute URI of the request, not the bare path the AC's prose says.
        $target = $this->client->getRequest()->getSession()->get('_security.main.target_path');
        self::assertIsString($target);
        self::assertSame('/sell/drafts', parse_url($target, \PHP_URL_PATH));
        self::assertNull(parse_url($target, \PHP_URL_QUERY));
        self::assertSame($before, $this->rows());
    }

    public function testSigningInAfterTheLinkLandsOnYourListingsWhichShowsTheListingWithItsRenewForm(): void
    {
        $this->client->request('GET', '/sell/drafts');
        $this->signInThroughTheLoginForm($this->client, self::EMAIL, self::PASSWORD);

        self::assertResponseRedirects('http://localhost/sell/drafts', 302);
        $before = $this->rows();

        $page = $this->client->followRedirect();

        self::assertResponseStatusCodeSame(200);
        self::assertStringContainsString('Fender Precision V', $page->text());
        self::assertCount(1, $page->filter('form.draft-renew button'));
        self::assertSame($before, $this->rows(), 'A signed-in GET of the link changed a listing.');
    }

    public function testGettingTheRenewUrlIsStillMethodNotAllowed(): void
    {
        $this->signInThroughTheLoginForm($this->client, self::EMAIL, self::PASSWORD);
        $before = $this->rows();

        $this->client->request('GET', '/sell/drafts/'.$this->listingId.'/renew');

        self::assertResponseStatusCodeSame(405);
        self::assertSame($before, $this->rows());
    }
}
