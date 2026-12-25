<?php

declare(strict_types=1);

namespace App\Domain\Editorial\Entity;

use App\Domain\Editorial\Exception\ArticleNotDeletable;
use App\Domain\Editorial\Exception\ArticleNotPublished;
use App\Domain\Editorial\Exception\ArticleSlugFrozen;
use App\Domain\Editorial\ValueObject\ArticleId;
use App\Domain\Editorial\ValueObject\ArticleKind;
use App\Domain\Editorial\ValueObject\ArticleLede;
use App\Domain\Editorial\ValueObject\ArticleSlug;
use App\Domain\Editorial\ValueObject\ArticleStatus;
use App\Domain\Editorial\ValueObject\ArticleText;
use App\Domain\Editorial\ValueObject\ArticleTitle;
use App\Domain\Editorial\ValueObject\HeaderImage;
use App\Domain\Editorial\ValueObject\Subjects;

/**
 * One editorial page — a news item, a general article, a brand or a model page (ADR-0041). Written
 * by the admin; it has **no owner** (admin-only, no author column, nothing to erase) and imports
 * nothing from another context: no fact it decides on belongs to anyone else (decision 1).
 *
 * THE RULES (the Editorial series):
 * - E-1, the kind is fixed at birth; no method changes it.
 * - E-2…E-5, title, lede, text and slug — kept by their value objects.
 * - E-6, `(kind, slug)` is unique across every article, every status — kept by a unique index; the
 *   handler's pre-check only keeps the common case a clean refusal. Not decidable here: an
 *   aggregate cannot see the others.
 * - E-7, every field is required at birth and on every revise, so a draft is always complete.
 * - E-8, the lifecycle `Draft → Published ⇄ Unpublished`; nothing returns to `Draft`; `unpublish()`
 *   on a draft is refused; a repeated `publish()` or `unpublish()` is a no-op.
 * - E-9, `publishedAt` is null exactly until the first publish, then fixed forever.
 * - E-10, once ever published, the slug never changes — checked before anything is assigned.
 * - E-11, only a draft may be deleted.
 * - E-12, an article is public iff `Published` — kept by the two public reads, in SQL.
 * - E-13, the rendered body is safe HTML — a presentation rule, kept in Infrastructure
 *   (`ArticleMarkdown`), not here: nothing inside the hexagon renders an article.
 * - G-8, the gear it is about (`Subjects`, ADR-0045): parts of the article, replaced by every revise,
 *   in every status; unlike the slug they are never frozen.
 * - E-14, no header image or one complete one (ADR-0046) — kept by `HeaderImage`, held whole or not at all.
 * - E-15, the header image may be set, replaced, re-described or removed in every status, and never
 *   changes status, slug or `publishedAt`. `revise()` does not carry it, so it keeps it.
 * - E-16, its alt text — kept by `AltText`.
 *
 * THE LIFECYCLE IS `Listing`'S SHAPE, COPIED A THIRD TIME, NOT SHARED (decision 3; `ServiceProvider`
 * is the second copy). Two differences, on purpose — do not "align" them:
 * 1. **No gate.** `Listing::publish()` re-checks completeness because its category's schema can
 *    change under it; here every field is required at birth and on every revise (E-7), so nothing
 *    can be missing by the time an article is published (`ServiceProvider`'s reason).
 * 2. **`publishedAt` never moves (E-9).** `Listing` and `ServiceProvider` set it on every
 *    publish-again. Here it is a **public fact** — the date printed on a news item and the order of
 *    `/news` — so republishing after a typo fix must not bump an old story to the top.
 * No base class, trait or shared enum with either.
 *
 * E-10 is keyed on **"ever published"** (`publishedAt !== null`), never on the current status: an
 * unpublished article's URL may already be linked and indexed, and it may be republished.
 *
 * No events (decision 8): nothing consumes one. Hence no `RecordsEvents`. No `version`, no lock: one
 * admin, last write wins, and every save is a whole valid state.
 *
 * Properties are plain `private`, not `readonly` (ADR-0007): Doctrine hydrates them.
 */
final class Article
{
    private ArticleStatus $status = ArticleStatus::Draft;

    private ?\DateTimeImmutable $publishedAt = null;

    private ?HeaderImage $headerImage = null;

    private function __construct(
        private ArticleId $id,
        private ArticleKind $kind,
        private ArticleTitle $title,
        private ArticleSlug $slug,
        private ArticleLede $lede,
        private ArticleText $text,
        private Subjects $subjects,
    ) {
    }

    /**
     * A new article is a draft (E-8), complete from birth (E-7). The only constructor.
     */
    public static function draft(
        ArticleId $id,
        ArticleKind $kind,
        ArticleTitle $title,
        ArticleSlug $slug,
        ArticleLede $lede,
        ArticleText $text,
        Subjects $subjects,
    ): self {
        return new self($id, $kind, $title, $slug, $lede, $text, $subjects);
    }

    /**
     * Replaces title, slug, lede, text and subjects at once, in every status; never changes the kind (E-1), the
     * status or `publishedAt`. Order: E-10 → assign.
     *
     * @throws ArticleSlugFrozen E-10 — before anything is assigned, so a refusal leaves the article as it was
     */
    public function revise(ArticleTitle $title, ArticleSlug $slug, ArticleLede $lede, ArticleText $text, Subjects $subjects): void
    {
        if ($this->wasEverPublished() && !$this->slug->equals($slug)) {
            throw ArticleSlugFrozen::create();
        }

        $this->title = $title;
        $this->slug = $slug;
        $this->lede = $lede;
        $this->text = $text;
        $this->subjects = $subjects;
    }

    /** Sets the header image, or replaces the current one (E-15). The old files are the handler's. */
    public function illustrate(HeaderImage $image): void
    {
        $this->headerImage = $image;
    }

    /** Without a header image a no-op (E-15). */
    public function removeHeaderImage(): void
    {
        $this->headerImage = null;
    }

    /**
     * Makes a draft or an unpublished article public; on a published one a no-op. **No gate** — see
     * the class docblock. `publishedAt` is set by the first publish only (E-9).
     *
     * @param \DateTimeImmutable $now the `Clock` port's now (whole seconds, ADR-0007)
     */
    public function publish(\DateTimeImmutable $now): void
    {
        if (ArticleStatus::Published === $this->status) {
            return;
        }

        $this->status = ArticleStatus::Published;
        $this->publishedAt ??= $now;
    }

    /**
     * Takes a published article down; everything, `publishedAt` included, is kept. On an unpublished
     * article a no-op; on a draft refused — it was never public (E-8).
     *
     * @throws ArticleNotPublished E-8
     */
    public function unpublish(): void
    {
        if (ArticleStatus::Draft === $this->status) {
            throw ArticleNotPublished::cannotUnpublish();
        }

        $this->status = ArticleStatus::Unpublished;
    }

    /**
     * E-11: only a draft — never public, so no URL to break — may vanish. A published URL is
     * unpublished, never 404'd by a delete. The aggregate holds the rule because it can be wrong
     * (ADR-0012's test, answered the other way: here deletion has a rule); the repository removes.
     *
     * @throws ArticleNotDeletable
     */
    public function assertDeletable(): void
    {
        if (ArticleStatus::Draft !== $this->status) {
            throw ArticleNotDeletable::create();
        }
    }

    /** E-10's fact, and the edit form's: the slug field is read-only exactly when this is true. */
    public function wasEverPublished(): bool
    {
        return null !== $this->publishedAt;
    }

    public function id(): ArticleId
    {
        return $this->id;
    }

    public function kind(): ArticleKind
    {
        return $this->kind;
    }

    public function title(): ArticleTitle
    {
        return $this->title;
    }

    public function slug(): ArticleSlug
    {
        return $this->slug;
    }

    public function lede(): ArticleLede
    {
        return $this->lede;
    }

    public function text(): ArticleText
    {
        return $this->text;
    }

    public function subjects(): Subjects
    {
        return $this->subjects;
    }

    public function headerImage(): ?HeaderImage
    {
        return $this->headerImage;
    }

    public function status(): ArticleStatus
    {
        return $this->status;
    }

    public function publishedAt(): ?\DateTimeImmutable
    {
        return $this->publishedAt;
    }
}
