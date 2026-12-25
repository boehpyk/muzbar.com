<?php

declare(strict_types=1);

namespace App\Tests\Functional\PublicStyles;

use App\Tests\Factory\AttributeFactory;
use App\Tests\Factory\CategoryFactory;
use App\Tests\Support\ClearsRateLimiters;
use App\Tests\Support\RegistersAUserWithKnownCredentials;
use App\Tests\Support\SignsInThroughTheLoginForm;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;

/**
 * public-styles AC-3: admin pages carry no public CSS, and every admin template is on the admin layout.
 */
final class AdminLayoutTest extends WebTestCase
{
    use ClearsRateLimiters;
    use RegistersAUserWithKnownCredentials;
    use SignsInThroughTheLoginForm;

    private const string PASSWORD = 'a-correct-password-1';

    private KernelBrowser $client;

    protected function setUp(): void
    {
        $this->client = static::createClient();
        $this->client->disableReboot();
        $this->clearRateLimiterPool();
    }

    public function testAdminPagesLinkNoPublicStylesheetAndNoAppStylesheet(): void
    {
        // Admin is granted before sign-in: a role change would log the session out (CLAUDE.md).
        $this->registerUserWithKnownCredentials('admin@example.com', self::PASSWORD, verified: true, admin: true);
        $category = CategoryFactory::createOne();
        AttributeFactory::new()->inCategory($category)->create();
        $this->signInThroughTheLoginForm($this->client, 'admin@example.com', self::PASSWORD);

        foreach (['/admin/categories', '/admin/categories/'.$category->id()->toString().'/attributes', '/admin/articles', '/admin/articles/new'] as $path) {
            $page = $this->client->request('GET', $path);
            self::assertResponseStatusCodeSame(200, $path);
            self::assertGreaterThan(0, $page->filter('body')->count(), $path);
            $hrefs = $page->filter('[href]')->each(static fn ($node): string => (string) $node->attr('href'));
            foreach ($hrefs as $href) {
                self::assertStringNotContainsString('/assets/styles/public-', $href, $path);
                self::assertStringNotContainsString('/assets/styles/app-', $href, $path);
            }

            // admin-styles: its own document — the Tailwind stylesheet, the admin menu, no public chrome.
            self::assertCount(1, $page->filter('link[rel="stylesheet"][href*="/assets/styles/admin-"]'), $path);
            self::assertCount(0, $page->filter('.site-header, .site-nav'), $path);
            self::assertCount(0, $page->filter('link[href*="/assets/fonts/"]'), $path);
            self::assertCount(1, $page->filter('nav[aria-label="Admin"]'), $path);
        }
    }

    public function testTheAdminMenuLinksEverySectionAndMarksTheCurrentOne(): void
    {
        $this->registerUserWithKnownCredentials('admin@example.com', self::PASSWORD, verified: true, admin: true);
        $this->signInThroughTheLoginForm($this->client, 'admin@example.com', self::PASSWORD);

        $page = $this->client->request('GET', '/admin/articles?kind=brand');
        $menu = $page->filter('nav[aria-label="Admin"] a');
        self::assertSame(
            ['/admin/categories', '/admin/articles', '/admin/articles?kind=news', '/admin/articles?kind=general', '/admin/articles?kind=brand', '/admin/articles?kind=model', '/admin/gear', '/admin/places', '/admin/places?kind=studio', '/admin/places?kind=rehearsal_space', '/admin/places?kind=shop', '/admin/listings', '/admin/users'],
            $menu->each(static fn ($a): string => (string) $a->attr('href')),
        );
        self::assertSame(['/admin/articles?kind=brand'], $page->filter('nav[aria-label="Admin"] a[aria-current="page"]')->each(static fn ($a): string => (string) $a->attr('href')));
    }

    public function testAMalformedKindStillRendersTheMenu(): void
    {
        $this->registerUserWithKnownCredentials('admin@example.com', self::PASSWORD, verified: true, admin: true);
        $this->signInThroughTheLoginForm($this->client, 'admin@example.com', self::PASSWORD);

        foreach (['/admin/articles', '/admin/places', '/admin/listings', '/admin/users'] as $path) {
            $page = $this->client->request('GET', $path.'?kind[]=news');
            self::assertResponseIsSuccessful($path);
            self::assertCount(13, $page->filter('nav[aria-label="Admin"] a'), $path);
        }
    }

    public function testAdminRedirectsAnAdminToCategories(): void
    {
        $this->registerUserWithKnownCredentials('admin@example.com', self::PASSWORD, verified: true, admin: true);
        $this->signInThroughTheLoginForm($this->client, 'admin@example.com', self::PASSWORD);

        $this->client->request('GET', '/admin');
        self::assertResponseRedirects('/admin/categories');
    }

    public function testAdminIsClosedToANonAdmin(): void
    {
        $this->registerUserWithKnownCredentials('member@example.com', self::PASSWORD, verified: true);
        $this->signInThroughTheLoginForm($this->client, 'member@example.com', self::PASSWORD);

        $this->client->request('GET', '/admin');
        self::assertResponseStatusCodeSame(403);
    }

    public function testEveryAdminTemplateExtendsTheAdminLayout(): void
    {
        $root = self::getContainer()->getParameter('kernel.project_dir');
        // editorial-articles AC-31: the scan covers editorial/admin too (ADR-0006 amendment);
        // admin-moderation AC-21: directory/admin and listing/admin too, each with its @source line.
        $css = (string) file_get_contents($root.'/assets/styles/admin.css');
        foreach (['catalog/admin' => 6, 'editorial/admin' => 3, 'directory/admin' => 2, 'listing/admin' => 2, 'identity/admin' => 3] as $dir => $atLeast) {
            self::assertStringContainsString('@source "../../templates/'.$dir.'";', $css, $dir);
            $files = glob($root.'/templates/'.$dir.'/*.twig');
            self::assertIsArray($files);
            self::assertGreaterThanOrEqual($atLeast, \count($files), 'The scan must have seen the admin templates of '.$dir.'.');

            foreach ($files as $file) {
                self::assertStringStartsWith("{% extends 'admin/layout.html.twig' %}", (string) file_get_contents($file), $file);
            }
        }
    }
}
