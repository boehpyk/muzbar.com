<?php

declare(strict_types=1);

namespace App\Tests\Functional\Editorial;

use App\Application\Editorial\Command\AddGearBrand;
use App\Application\Editorial\Command\AddGearModel;
use App\Application\Editorial\Command\DraftArticle;
use App\Application\Editorial\Command\RenameGearModel;
use App\Application\Editorial\Handler\AddGearBrandHandler;
use App\Application\Editorial\Handler\AddGearModelHandler;
use App\Application\Editorial\Handler\DraftArticleHandler;
use App\Application\Editorial\Handler\RenameGearModelHandler;
use App\Domain\Catalog\Entity\Attribute;
use App\Domain\Catalog\Entity\Category;
use App\Domain\Editorial\Exception\UnknownGear;
use App\Domain\Editorial\Port\GearBrandRepository;
use App\Domain\Listing\Entity\Listing;
use App\Infrastructure\Editorial\Persistence\Doctrine\DoctrineGearBrandRepository;
use App\Tests\Factory\ArticleFactory;
use App\Tests\Factory\AttributeFactory;
use App\Tests\Factory\CategoryFactory;
use App\Tests\Factory\ListingFactory;
use App\Tests\Fixture\MovableClock;
use App\Tests\Support\ActsAsAnAdmin;
use App\Tests\Support\ClearsRateLimiters;
use PHPUnit\Framework\Attributes\TestWith;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\DomCrawler\Crawler;

/**
 * gear-reference S3 over HTTP, AC-13 … AC-18: articles on a listing page, live listings on an article
 * page, the "About" field, and gear an article is about. Two gear brands hold a model of the same
 * name, so a match that forgets the brand shows the wrong row.
 */
final class GearSubjectsTest extends WebTestCase
{
    use ActsAsAnAdmin;
    use ClearsRateLimiters;

    private const string UNKNOWN = '0193a000-0000-7000-8000-00000000dead';

    private MovableClock $clock;
    private Category $instruments;
    private Attribute $brand;
    private Attribute $model;
    private string $fender;
    private string $korg;
    private string $fenderSh;
    private string $korgSh;

    protected function setUp(): void
    {
        $this->bootClient();
        $this->clock = MovableClock::install(self::getContainer());

        $this->instruments = CategoryFactory::createOne();
        $this->brand = AttributeFactory::new()->inCategory($this->instruments)->coded('brand')->labelled('Brand')->choice(['FENDER', 'Korg', 'Zoom'])->create();
        $this->model = AttributeFactory::new()->inCategory($this->instruments)->coded('model')->labelled('Model')->text()->create();

        $this->fender = $this->gearBrand('Fender');
        $this->korg = $this->gearBrand('Korg');
        $this->fenderSh = $this->gearModel($this->fender, 'SH-200');
        $this->korgSh = $this->gearModel($this->korg, 'SH-200');
    }

    private function gearBrand(string $name): string
    {
        return self::getContainer()->get(AddGearBrandHandler::class)(new AddGearBrand($name));
    }

    private function gearModel(string $brandId, string $name): string
    {
        return self::getContainer()->get(AddGearModelHandler::class)(new AddGearModel($brandId, $name));
    }

    private function optionId(string $label): string
    {
        $id = $this->db->fetchOne('SELECT id FROM catalog_attribute_option WHERE label = ?', [$label]);
        self::assertIsString($id);

        return $id;
    }

    private function listing(string $title, ?string $brand = 'FENDER', ?string $model = 'sh 200'): ListingFactory
    {
        $values = [];
        if (null !== $brand) {
            $values[$this->brand->id()->toString()] = $this->optionId($brand);
        }
        if (null !== $model) {
            $values[$this->model->id()->toString()] = $model;
        }

        return ListingFactory::new()->inCategory($this->instruments)->titled($title)->withValues($values);
    }

    /**
     * @param list<string> $brands
     * @param list<string> $models
     */
    private function article(string $title, array $brands, array $models, int $hoursAgo = 1): ArticleFactory
    {
        return ArticleFactory::new()->titled($title)->about($brands, $models)->published(new \DateTimeImmutable('@'.(time() - 3600 * $hoursAgo)));
    }

    /** @return list<string> the titles in the listing page's section */
    private function articlesOn(Listing $listing): array
    {
        $page = $this->client->request('GET', '/listings/'.$listing->id()->toString());
        self::assertResponseIsSuccessful();
        $titles = $page->filter('aside.listing-articles a')->each(static fn (Crawler $a): string => $a->text());
        self::assertCount([] === $titles ? 0 : 1, $page->filter('aside.listing-articles'), 'No empty section.');

        return $titles;
    }

    /** @return list<string> the rows of the article page's section */
    private function listingsOn(string $slug): array
    {
        $page = $this->client->request('GET', '/news/'.$slug);
        self::assertResponseIsSuccessful();
        $rows = $page->filter('aside.article-listings li')->each(static fn (Crawler $li): string => $li->text());
        self::assertCount([] === $rows ? 0 : 1, $page->filter('aside.article-listings'), 'No empty section.');

        return $rows;
    }

    // ---------------------------------------------------------------- AC-13, AC-14: listing → articles

    public function testAListingShowsItsModelsArticlesNewestFirstAndItsBrandsOnlyWhenThereAreNone(): void
    {
        $listing = $this->listing('A synth')->published()->create();
        $this->article('About Fender', [$this->fender], [], 1)->create();
        $this->article('About Korg SH-200', [$this->korg], [$this->korgSh], 1)->create();
        ArticleFactory::new()->titled('A draft')->about([$this->fender], [$this->fenderSh])->create();
        ArticleFactory::new()->titled('Taken down')->about([$this->fender], [$this->fenderSh])->unpublished()->create();

        self::assertSame(['About Fender'], $this->articlesOn($listing), 'No published article about the model: the brand\'s.');

        // Created newest last, so an id order would differ from the publication order.
        foreach ([3 => 'Second', 2 => 'First', 7 => 'Sixth', 6 => 'Fifth', 5 => 'Fourth', 4 => 'Third'] as $hours => $title) {
            $this->article($title, [], [$this->fenderSh], $hours)->slugged(strtolower($title))->create();
        }

        self::assertSame(['First', 'Second', 'Third', 'Fourth', 'Fifth'], $this->articlesOn($listing));
        self::assertSelectorExists('aside.listing-relay + aside.listing-articles a[href="/news/first"]');
    }

    public function testNoBrandAnUnlistedBrandOrAnArchivedBrandAttributeShowsNoArticlesButAStaleOptionDoes(): void
    {
        $this->article('About Fender', [$this->fender], [$this->fenderSh])->create();
        $shown = $this->listing('Shown')->published()->create();

        self::assertSame([], $this->articlesOn($this->listing('No brand', null)->published()->create()));
        self::assertSame([], $this->articlesOn($this->listing('Unlisted brand', 'Zoom')->published()->create()));
        self::assertSame(['About Fender'], $this->articlesOn($shown));
        self::assertSame(['About Fender'], $this->articlesOn($this->listing('No model', 'FENDER', null)->published()->create()));

        $this->db->executeStatement("UPDATE catalog_attribute_option SET archived_at = now() WHERE label = 'FENDER'");
        self::assertSame(['About Fender'], $this->articlesOn($shown), 'A stale Brand is still shown, so it still matches.');

        $this->db->executeStatement("UPDATE catalog_attribute SET archived_at = now() WHERE code = 'brand'");
        self::assertSame([], $this->articlesOn($shown), 'A dormant Brand is not shown, and a Model without a Brand matches nothing.');
    }

    public function testAModelAddedLaterReachesAnOldListingWithNoWriteToIt(): void
    {
        $listing = $this->listing('Old', 'Korg', 'Volca Keys')->published()->create();
        $stored = fn (): array => [
            $this->db->fetchAllAssociative('SELECT *, xmin::text AS xmin FROM listing_listing'),
            $this->db->fetchAllAssociative('SELECT *, xmin::text AS xmin FROM listing_attribute_value ORDER BY attribute_id'),
        ];
        $before = $stored();
        self::assertSame([], $this->articlesOn($listing));

        $this->article('About the Volca', [], [$this->gearModel($this->korg, 'volca-keys')])->create();

        self::assertSame(['About the Volca'], $this->articlesOn($listing));
        self::assertSame($before, $stored());
    }

    // ---------------------------------------------------------------- AC-15: article → listings

    public function testAnArticleShowsLiveListingsOfItsModelsAndThoseOfItsBrandsOnlyWhenThereAreNone(): void
    {
        $at = static fn (int $hoursAgo): \DateTimeImmutable => new \DateTimeImmutable('@'.(time() - 3600 * $hoursAgo));
        $this->article('Both', [$this->fender], [$this->fenderSh])->slugged('both')->create();
        $this->article('Model only', [], [$this->fenderSh])->slugged('model-only')->create();
        $this->listing('Same model, other brand', 'Korg')->published()->create();
        $this->listing('Draft')->create();
        $this->listing('Withdrawn')->withdrawn()->create();
        $this->listing('Taken down')->takenDown()->create();
        $this->listing('Expired')->published($at(24 * 31))->create();
        $this->listing('Fender, other model', 'FENDER', 'Strat')->pricedAt('1234.50')->published($at(2))->create();
        $this->listing('Fender, no model', 'FENDER', null)->published($at(3))->create();

        self::assertSame(['Fender, other model 1234.50 EUR', 'Fender, no model 1234.50 EUR'], $this->listingsOn('both'));
        self::assertSame([], $this->listingsOn('model-only'), 'A model subject does not make the article about its brand.');

        foreach ([5 => 'Fourth', 4 => 'Third', 8 => 'Seventh', 2 => 'First', 3 => 'Second', 6 => 'Fifth', 7 => 'Sixth'] as $hours => $title) {
            $this->listing($title)->pricedAt('10')->published($at($hours))->create();
        }

        $six = array_map(static fn (string $title): string => $title.' 10.00 EUR', ['First', 'Second', 'Third', 'Fourth', 'Fifth', 'Sixth']);
        self::assertSame($six, $this->listingsOn('both'));
        self::assertSame($six, $this->listingsOn('model-only'));
        self::assertMatchesRegularExpression('~^/listings/[0-9a-f-]{36}$~', (string) $this->client->getCrawler()->filter('aside.article-listings a')->attr('href'));
    }

    public function testAnArticleAboutModelsOfTwoBrandsKeepsEachModelWithItsOwnBrand(): void
    {
        $this->article('About', [], [$this->fenderSh, $this->gearModel($this->korg, 'Volca')])->slugged('about')->create();
        $this->listing('Korg with Fender\'s model', 'Korg', 'SH-200')->published()->create();
        $this->listing('Fender with Korg\'s model', 'FENDER', 'Volca')->published()->create();
        self::assertSame([], $this->listingsOn('about'));

        $this->listing('Volca', 'Korg', 'VOLCA')->pricedAt('10')->published()->create();
        self::assertSame(['Volca 10.00 EUR'], $this->listingsOn('about'));
    }

    public function testAListingIsOnTheArticlePageAtItsExpirySecondAndGoneOneSecondLater(): void
    {
        $this->article('About', [], [$this->fenderSh])->slugged('about')->create();
        $expiresAt = $this->listing('Synth')->pricedAt('10')->published()->create()->expiresAt();
        self::assertNotNull($expiresAt);

        $this->clock->at($expiresAt);
        self::assertSame(['Synth 10.00 EUR'], $this->listingsOn('about'));

        $this->clock->at($expiresAt->modify('+1 second'));
        self::assertSame([], $this->listingsOn('about'));
    }

    public function testAListingWithAStaleBrandOrASecondModelValueIsListedOnce(): void
    {
        $this->article('About', [$this->fender], [])->slugged('about')->create();
        $listing = $this->listing('Synth')->pricedAt('10')->published()->create();
        // A second, dormant Model value: another root's attribute, left by a category move.
        $other = AttributeFactory::new()->inCategory(CategoryFactory::createOne())->coded('model')->text()->create();
        $this->db->executeStatement("INSERT INTO listing_attribute_value (listing_id, attribute_id, value_text) VALUES (?, ?, 'Old text')", [$listing->id()->toString(), $other->id()->toString()]);
        $this->db->executeStatement("UPDATE catalog_attribute_option SET archived_at = now() WHERE label = 'FENDER'");

        self::assertSame(['Synth 10.00 EUR'], $this->listingsOn('about'));
    }

    // ---------------------------------------------------------------- AC-16: the About field

    /**
     * Posts the form of `$path` with the page's own values, `$fields` on top.
     *
     * @param array<string, string> $fields
     */
    private function save(string $path, array $fields, string $button = 'save'): Crawler
    {
        $form = $this->client->request('GET', $path)->filter('form[name="article_form"]')->form();
        /** @var array{article_form: array<string, string>} $values */
        $values = $form->getPhpValues();

        return $this->client->request('POST', $path, ['article_form' => $fields + [$button => ''] + $values['article_form']]);
    }

    /** @return array{brands: list<string>, models: list<string>} */
    private function subjects(string $id): array
    {
        $json = $this->db->fetchOne('SELECT subjects FROM editorial_article WHERE id = ?', [$id]);
        self::assertIsString($json);
        /** @var array{brands: list<string>, models: list<string>} $subjects */
        $subjects = json_decode($json, true, flags: \JSON_THROW_ON_ERROR);

        return $subjects;
    }

    private function aboutText(string $id): string
    {
        return $this->client->request('GET', "/admin/articles/{$id}/edit")->filter('#article_form_about')->text(null, false);
    }

    public function testAboutLinesResolveByMatchKeyCollapseRepeatsAndPreFillWithTheCurrentNames(): void
    {
        $this->signInAsAda();
        $this->save('/admin/articles/new', [
            'kind' => 'news', 'title' => 'A synth', 'slug' => 'a-synth', 'lede' => 'Lede.', 'text' => 'Text.',
            'about' => "korg > sh 200\r\n\r\n  FENDER \r\nfender\r\nKorg>SH-200",
        ]);
        self::assertResponseStatusCodeSame(303);
        $id = $this->db->fetchOne('SELECT id FROM editorial_article');
        self::assertIsString($id);

        self::assertSame(['brands' => [$this->fender], 'models' => [$this->korgSh]], $this->subjects($id));
        self::assertSame("Fender\nKorg > SH-200", trim($this->aboutText($id)));

        // Saving and publishing the page as it stands keeps them; blank clears them, whatever the status.
        $this->save("/admin/articles/{$id}/edit", [], 'publish');
        self::assertResponseStatusCodeSame(303);
        self::assertSame(['brands' => [$this->fender], 'models' => [$this->korgSh]], $this->subjects($id));
        $address = $this->db->fetchAssociative('SELECT kind, slug, status, published_at FROM editorial_article');

        $this->clock->at(new \DateTimeImmutable('+1 day'));
        $this->save("/admin/articles/{$id}/edit", ['about' => " \n"]);
        self::assertResponseStatusCodeSame(303);
        self::assertSame(['brands' => [], 'models' => []], $this->subjects($id));
        self::assertSame($address, $this->db->fetchAssociative('SELECT kind, slug, status, published_at FROM editorial_article'));
    }

    public function testABrandNameHoldingTheSeparatorSurvivesASaveOfThePageAsItStands(): void
    {
        $this->signInAsAda();
        $brand = $this->gearBrand('A > B');
        $id = ArticleFactory::new()->about([$brand], [$this->gearModel($brand, 'X > Y')])->create()->id()->toString();
        $before = $this->subjects($id);

        $this->save("/admin/articles/{$id}/edit", []);

        self::assertResponseStatusCodeSame(303);
        self::assertSame($before, $this->subjects($id));
    }

    public function testEveryUnknownLineIsNamedByNumberTheInputIsKeptAndNothingIsWritten(): void
    {
        $this->signInAsAda();
        $id = ArticleFactory::new()->about([$this->korg])->create()->id()->toString();
        $row = $this->db->fetchAssociative('SELECT *, xmin::text AS xmin FROM editorial_article');
        // 2 blank; 3 no such brand; 4 a model of another name; 5 a brand asked for with an empty model; 6 no brand.
        $about = "Fender\n\nMoog\nFender > Strat\nFender >\n> SH-200";

        $page = $this->save("/admin/articles/{$id}/edit", ['about' => $about, 'title' => 'Changed']);

        self::assertResponseStatusCodeSame(422);
        $field = $page->filter('#article_form_about');
        self::assertSame($about, ltrim($field->text(null, false), "\n"));
        $text = $field->ancestors()->first()->text();
        foreach ([1 => false, 2 => false, 3 => true, 4 => true, 5 => true, 6 => true] as $line => $refused) {
            self::assertSame($refused, str_contains($text, "Line {$line}: no such brand or model in the gear list."), "Line {$line}");
        }
        self::assertSame($row, $this->db->fetchAssociative('SELECT *, xmin::text AS xmin FROM editorial_article'));
    }

    public function testALeadingBlankLineIsNotCountedBecauseTheBrowserDropsItFromTheRefusedText(): void
    {
        $this->signInAsAda();

        $page = $this->save('/admin/articles/'.ArticleFactory::createOne()->id()->toString().'/edit', ['about' => "\r\nMoog\r\n\r\nKorg > Nope"]);

        $text = $page->filter('#article_form_about')->ancestors()->first()->text();
        self::assertStringContainsString('Line 1:', $text);
        self::assertStringContainsString('Line 3:', $text);
        self::assertStringNotContainsString('Line 2:', $text);
    }

    public function testMoreThanTwentyBrandsAreRefusedOnTheField(): void
    {
        $this->signInAsAda();
        $id = ArticleFactory::createOne()->id()->toString();
        $names = array_map(static fn (int $n): string => 'Brand '.$n, range(1, 21));
        array_map($this->gearBrand(...), $names);

        $page = $this->save("/admin/articles/{$id}/edit", ['about' => implode("\n", $names)]);
        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('An article can be about at most 20 brands and 20 models.', $page->filter('#article_form_about')->ancestors()->first()->text());
        self::assertSame(['brands' => [], 'models' => []], $this->subjects($id));

        $this->save("/admin/articles/{$id}/edit", ['about' => implode("\n", \array_slice($names, 0, 20))]);
        self::assertResponseStatusCodeSame(303);
        self::assertCount(20, $this->subjects($id)['brands']);
    }

    public function testGearDeletedBetweenResolvingAndSavingIsA422OnTheField(): void
    {
        $id = ArticleFactory::createOne()->id()->toString();
        // A fresh kernel (same DAMA transaction): the fixtures have already built the real repository.
        self::ensureKernelShutdown();
        $this->bootClient();
        $gone = self::createStub(GearBrandRepository::class);
        $gone->method('allExist')->willReturn(false);
        self::getContainer()->set(DoctrineGearBrandRepository::class, $gone);
        $this->signInAsAda();

        $page = $this->save("/admin/articles/{$id}/edit", ['about' => 'Fender']);

        self::assertResponseStatusCodeSame(422);
        self::assertStringContainsString('Something here is no longer in the gear list. Check each line.', $page->filter('#article_form_about')->ancestors()->first()->text());
        self::assertSame(['brands' => [], 'models' => []], $this->subjects($id));
    }

    /**
     * @param list<string> $brandIds
     * @param list<string> $modelIds
     */
    #[TestWith([[self::UNKNOWN], []])]
    #[TestWith([[], [self::UNKNOWN]])]
    #[TestWith([['not-an-id'], []])]
    #[TestWith([[], ['not-an-id']])]
    public function testTheHandlerRefusesGearThatDoesNotExist(array $brandIds, array $modelIds): void
    {
        $draft = self::getContainer()->get(DraftArticleHandler::class);

        try {
            $draft(new DraftArticle('news', 'Title', 'title', 'Lede.', 'Text.', $brandIds, $modelIds));
            self::fail('Expected UnknownGear.');
        } catch (UnknownGear) {
            self::assertSame(0, $this->rowsIn('editorial_article'));
        }
    }

    // ---------------------------------------------------------------- AC-17: linked gear

    #[TestWith(['draft'])]
    #[TestWith(['published'])]
    #[TestWith(['unpublished'])]
    public function testGearAnArticleIsAboutIsNotDeletedWhateverTheArticlesStatus(string $status): void
    {
        $this->signInAsAda();
        $moog = $this->gearBrand('Moog');
        $factory = ArticleFactory::new()->about([$moog], [$this->fenderSh]);
        (match ($status) {
            'draft' => $factory,
            'published' => $factory->published(),
            default => $factory->unpublished(),
        })->create();
        $token = $this->client->request('GET', '/admin/gear')->filter('main input[name="_token"]')->first()->attr('value');

        foreach (["/admin/gear/{$moog}/delete", "/admin/gear/{$this->fender}/models/{$this->fenderSh}/delete"] as $path) {
            $this->client->request('POST', $path, ['_token' => $token]);
            self::assertResponseStatusCodeSame(303);
            self::assertSame('An article is about this. Edit the article first.', $this->flashes());
        }
        self::assertSame([3, 2], [$this->rowsIn('editorial_gear_brand'), $this->rowsIn('editorial_gear_model')]);

        $this->client->request('POST', "/admin/gear/{$this->korg}/models/{$this->korgSh}/delete", ['_token' => $token]);
        self::assertSame('Model deleted.', $this->flashes(), 'Control: gear no article is about.');
    }

    public function testRenamingLinkedGearKeepsTheLinkAndMatchingFollowsTheNewName(): void
    {
        $this->article('About', [], [$this->fenderSh])->slugged('about')->create();
        $this->listing('Old name')->pricedAt('10')->published()->create();
        $this->listing('New name', 'FENDER', 'sh 201')->pricedAt('10')->published()->create();
        self::assertSame(['Old name 10.00 EUR'], $this->listingsOn('about'));

        self::getContainer()->get(RenameGearModelHandler::class)(new RenameGearModel($this->fender, $this->fenderSh, 'SH-201'));

        self::assertSame(['New name 10.00 EUR'], $this->listingsOn('about'));
    }

    // ---------------------------------------------------------------- AC-18: budgets and privacy

    public function testThePagesStayWithinTheirStatementBudgetsAndNameNoSeller(): void
    {
        $id = $this->article('About', [$this->fender], [$this->fenderSh])->slugged('about')->create()->id()->toString();
        $this->article('Nothing', [], [])->slugged('nothing')->create();
        $with = $this->listing('With a brand')->published()->create()->id()->toString();
        $without = $this->listing('Without', null)->published()->create()->id()->toString();

        // No choice value on `$without`, so no option-label statement either.
        $budgets = ["/listings/{$with}" => 6, "/listings/{$without}" => 4, '/news/about' => 4, '/news/nothing' => 1, '/news' => 1];
        $this->signInAsAda();
        $budgets["/admin/articles/{$id}/edit"] = 2;

        foreach ($budgets as $path => $budget) {
            $sql = $this->recorded($path);
            self::assertResponseIsSuccessful($path);
            self::assertCount($budget, $sql, $path."\n".implode("\n", $sql));
            foreach ($sql as $statement) {
                self::assertMatchesRegularExpression('/^\s*(SELECT|WITH)/i', $statement, $path);
                self::assertStringNotContainsString('seller_id', str_replace('p.seller_id = l.seller_id', '', $statement), $path);
            }
        }
    }
}
