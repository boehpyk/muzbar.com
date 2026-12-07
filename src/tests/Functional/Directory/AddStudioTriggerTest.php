<?php

declare(strict_types=1);

namespace App\Tests\Functional\Directory;

use App\Tests\Support\ClearsRateLimiters;
use App\Tests\Support\RegistersAUserWithKnownCredentials;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * directory-provider-profile AC-26: "Add Studio" is the third overlay trigger (ADR-0015 / ADR-0036)
 * and the intended action survives sign-in. The existing triggers' tests stay in
 * `LoginOverlayMarkupTest` (which counts three guest triggers now).
 */
final class AddStudioTriggerTest extends WebTestCase
{
    use ClearsRateLimiters;
    use RegistersAUserWithKnownCredentials;

    private const string EMAIL = 'studio-owner@example.com';
    private const string PASSWORD = 'a-correct-password-1';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->clearRateLimiterPool();
        $this->registerUserWithKnownCredentials(self::EMAIL, self::PASSWORD, verified: true);
    }

    private function signInFromTheForm(): void
    {
        $this->client->submitForm('Sign in', ['_username' => self::EMAIL, '_password' => self::PASSWORD]);
        self::assertResponseRedirects();
    }

    private function addStudio(Crawler $page): Crawler
    {
        return $page->filter('header a')->reduce(static fn (Crawler $a): bool => 'Add Studio' === trim($a->text()));
    }

    public function testAGuestSeesExactlyOneAddStudioTriggerPointingAtLoginWithTheNewPlaceTarget(): void
    {
        $page = $this->client->request('GET', '/forgot-password');

        $trigger = $this->addStudio($page);
        self::assertCount(1, $trigger);
        self::assertNotNull($trigger->attr('data-auth-overlay'));
        $href = $trigger->attr('href');
        self::assertIsString($href);
        self::assertSame('/login', parse_url($href, \PHP_URL_PATH));
        $query = parse_url($href, \PHP_URL_QUERY);
        self::assertIsString($query);
        parse_str($query, $params);
        self::assertSame('/my-places/new', $params['_target_path'] ?? null);
        self::assertCount(1, $page->filter('a[data-auth-overlay]')->reduce(static fn (Crawler $a): bool => 'Add Studio' === trim($a->text())));
    }

    public function testASignedInMemberSeesAPlainLinkToTheNewPlaceFormWithoutATrigger(): void
    {
        $this->client->request('GET', '/login');
        $this->signInFromTheForm();

        $page = $this->client->request('GET', '/account');

        $link = $this->addStudio($page);
        self::assertCount(1, $link);
        self::assertSame('/my-places/new', $link->attr('href'));
        self::assertNull($link->attr('data-auth-overlay'));
        self::assertCount(0, $page->filter('a[data-auth-overlay]'));
    }

    public function testSigningInThroughTheTriggerLandsOnTheNewPlaceForm(): void
    {
        $page = $this->client->request('GET', '/forgot-password');
        $href = $this->addStudio($page)->attr('href');
        self::assertIsString($href);

        $this->client->request('GET', $href);
        self::assertResponseStatusCodeSame(200);
        $this->signInFromTheForm();

        self::assertSame('http://localhost/my-places/new', $this->client->getResponse()->headers->get('Location'));
        $form = $this->client->followRedirect();
        self::assertResponseStatusCodeSame(200);
        self::assertSame('Add your place', trim($form->filter('h1')->text()));
    }

    public function testAnAnonymousVisitOfTheFormIsItselfTheTargetAfterSignInAndNothingIsWritten(): void
    {
        $this->client->request('GET', '/my-places/new');
        self::assertResponseRedirects('/login');
        $this->client->followRedirect();

        $this->signInFromTheForm();

        self::assertSame('http://localhost/my-places/new', $this->client->getResponse()->headers->get('Location'));
        $db = self::getContainer()->get(Connection::class);
        self::assertInstanceOf(Connection::class, $db);
        self::assertSame(0, $db->fetchOne('SELECT count(*) FROM directory_service_provider'));
    }
}
