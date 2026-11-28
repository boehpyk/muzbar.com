# Technical Plan: seller-contact-handles

> The *how*. Disposable. Written after the feature-spec is drafted, approved with it before any code.
> Follows DDD canonical order. Decisions are numbered **D1…** so ADR-0029 can cite them.

## Decisions

**D1 — The handles live in `Listing`, on a new aggregate `SellerProfile`; not on Identity's `User`.**

| Option | For | Against |
|---|---|---|
| **A. `SellerProfile` in `Listing`** *(chosen)* | "How a buyer reaches the seller of an advertisement" is marketplace language — Listing already says **seller** (ADR-0019 d.2). The public page is Listing's; its read joins a **Listing** table, so no table name crosses a context (ADR-0019 d.4) and no new port or crossing exists. `identity_user` keeps holding nothing public, so listing-publish AC-22's whole-row scan stays **unchanged** — the strongest privacy test in the repo is not weakened. | One more table; `/profile` moves context. |
| B. Fields on `User` (Identity) | No new aggregate. | `User` (sign-in, roles, OAuth, I-1…I-29) grows marketplace fields — the god-user. The public page would need a **sixth crossing** into `identity_user` and `seller_id` in PHP to look it up; AC-22's account-row scan would have to exempt two columns of the auth table. Directory (Phase 3) will want a *different* contact model for a studio, which `User` cannot also be. |
| C. A new `Seller` bounded context | Purest. | A context with one aggregate and no rule of its own beyond L-18; Constitution §4's map would change for a profile that is, today, two columns. Revisit if the profile grows a name, bio and public page. |

**D2 — `SellerProfile`'s identity is the `SellerId`. No `nextIdentity()`.** One profile per seller is
the whole point; a separate UUID plus a unique `seller_id` is a column with no reader. The PK is
`seller_id`, so "one per seller" (L-20) is the primary key, not a rule anyone can forget. This is
the first aggregate whose id another context mints → **ADR-0007 amendment** (decision 5: *a 1:1
aggregate of another context's root borrows that root's id*). Still no FK (ADR-0009).

**D3 — Per-channel opt-in is stored; display is derived at read time, in SQL** (Q2). Four columns:
`phone`, `phone_shown`, `telegram`, `telegram_shown`. The aggregate owns the write rule (L-18); the
public read owns the display rule (L-19) as **one** `CASE WHEN … THEN … END` per channel in
`DbalSellerDrafts::findPublished()` — never a PHP `if` on a raw value (a raw phone in PHP is one
template edit from the page, listing-publish D10's argument). Nothing is copied onto
`listing_listing`, so consent changes need no job and cannot be late.

**D4 — The public read joins on `seller_id`; it still never selects it** (amends ADR-0021 d.10).
```sql
SELECT l.id, l.category_id, l.title, l.description, l.price_amount, l.price_currency, l.published_at,
       CASE WHEN p.phone_shown THEN p.phone END AS phone,
       CASE WHEN p.telegram_shown THEN p.telegram END AS telegram
FROM listing_listing l
LEFT JOIN listing_seller_profile p ON p.seller_id = l.seller_id
WHERE l.id = :id AND l.status = 'published'
```
`LEFT`, because a seller without a row must still have a page (AC-16). Same statement count (AC-17);
the join is a PK lookup. `seller_id` occurs exactly once, in the `ON` predicate; it is never in a
select list and never in PHP. `PublicListingTest` widens by **that one predicate** (AC-14) — the
roadmap's "for one named field only", made precise.

**D5 — `ProfileController` moves to `Infrastructure/Listing`** (Q7). Path `/profile`, name
`app_profile`, `#[IsGranted('ROLE_USER')]` + the anchored `access_control` line all stay, so
ADR-0015's overlay and intended-action tests are untouched. Template → `listing/profile.html.twig`.
ADR-0015 amendment: the placeholder now has content; the "no GET changes state" rule binds it (AC-11).

**D6 — `SellerProfile` writes run outside `holdSteady()`** (amends ADR-0019 d.5's wording from
"every Listing write" to **"every write of a `Listing`"**). The tree lock protects L-2 (a listing on a
leaf); a profile reads no Catalog fact, and calling the `Categories` port from a handler that has no
catalog question would teach that the lock is ritual. The rule stays uniform — per aggregate.

**D7 — No domain event.** No consumer, and the payload would be personal data (ADR-0008 "never a
secret", extended to PII). Recorded in ADR-0029.

**D8 — Parsing in the VOs is a closed ASCII whitelist, without `/u`.** Every byte outside the
alphabet — NUL, `\x7F`, any `\p{Cc}`, invalid UTF-8, full-width or Arabic-Indic digits — fails the
same regex, so the free-text footgun (pdo_pgsql truncating at NUL, SQLSTATE 22021) cannot reach the
column. Trim is **`trim($raw, ' ')`** — PHP's default list eats `\0` (mutation (l)).

**D9 — First-save race → 409, not 500.** No row exists until the first save; two concurrent first
saves both `persist()` and one dies on the PK. The controller catches
`UniqueConstraintViolationException` and re-renders 409 from the submitted data (the EM is closed,
so the re-render must not touch it — CLAUDE.md's closed-EM footgun). `ponytail:` comment at the catch:
*upgrade to `INSERT … ON CONFLICT` in `save()` if Sentry ever shows it matters*. Later saves are
last-writer-wins full replacements.

## Domain layer (pure PHP) — `App\Domain\Listing`

- **Aggregate `Entity/SellerProfile`** (`final class`, no `RecordsEvents`):
  - `static start(SellerId $seller): self` — no handles, nothing shown.
  - `changeContacts(?PhoneNumber $phone, bool $showPhone, ?TelegramHandle $telegram, bool $showTelegram): void`
    — checks **L-18** for phone, then Telegram, **before any assignment**; then replaces all four.
  - Readers: `sellerId()`, `phone(): ?PhoneNumber`, `showsPhone(): bool`, `telegram(): ?TelegramHandle`,
    `showsTelegram(): bool`.
  - Docblock: D1's "one person, two models" in three lines; L-18…L-20; "never copied onto a listing".
- **Invariants (Listing series continues after L-17):**
  - **L-18** — a channel can be shown only if it holds a handle (`shown ⇒ handle ≠ null`). Decided in
    `changeContacts()`; no CHECK constraint (the aggregate is the only writer; a hand-written CHECK on
    a mapped table is a re-diff risk — ADR-0021 d.8).
  - **L-19** — a handle appears on the seller's **published** listing pages, and only while its
    channel is shown; it is **derived on every read, never stored on a listing**. Kept by the one
    `findPublished()` statement (D3, D4).
  - **L-20** — one profile per seller, changed only by that seller: the profile's id **is** the
    `SellerId`, which the controller takes from the session (L-6's rule, by construction — there is
    no "someone else's profile" path to 404).
- **Value objects** (`final readonly`, `fromInput(string)` + `toString()`; blank is the caller's
  null, never passed in):
  - `ValueObject/PhoneNumber` — `trim(' ')`; ≤ 32 bytes; `^(\+|00)[0-9 -]+$`; strip spaces/hyphens and
    the prefix; digits `^[1-9][0-9]{6,14}$`; stored `'+'.$digits`. Constant `MAX_LENGTH = 16` for the
    column. ADR-free note in the docblock: no per-country rules (Q4 ceiling).
  - `ValueObject/TelegramHandle` — `trim(' ')`; strip **one** leading `@` (`str_starts_with` +
    `substr`, never `ltrim`); `^[A-Za-z](?:[A-Za-z0-9]|_(?!_)){3,30}[A-Za-z0-9]$`; case kept.
    `MAX_LENGTH = 32`.
  - A refusal from either `preg_match` that returns `false` is a refusal (compare `=== 1`).
- **Exceptions:** `InvalidPhoneNumber`, `InvalidTelegramHandle` (fixed messages, **no input echoed**),
  `ContactChannelEmpty` with `::phone()` / `::telegram()` and `channel(): string` for field mapping.
- **Domain events:** none (D7).
- **Port:** `Port/SellerProfileRepository` — `find(SellerId): ?SellerProfile`, `save(SellerProfile): void`.

## Application layer — `App\Application\Listing`

- **Command `ChangeSellerContacts`** (`final readonly`): `string $sellerId`, `string $phone`,
  `bool $showPhone`, `string $telegram`, `bool $showTelegram` — **no defaults** (the
  `ReviseListing::$attributes` precedent: a whole-set replace must be said).
- **Handler `ChangeSellerContactsHandler`:** `SellerId::fromString` → parse phone (blank after
  `trim(' ')` → null) → parse Telegram (same) → `find() ?? SellerProfile::start()` →
  `changeContacts()` → `save()`. One flush = one transaction; **not** inside `holdSteady()` (D6, with
  a call-site comment naming ADR-0019 d.5's amendment).
- **Idempotency:** a repeated identical POST writes identical values — no effect beyond the first.

## Infrastructure layer

- **Persistence:**
  - `Infrastructure/Listing/Persistence/Doctrine/mapping/SellerProfile.orm.xml` — table
    `listing_seller_profile`; `<id name="sellerId" column="seller_id" type="listing_seller_id">` with
    `<generator strategy="NONE"/>` (existing `SellerIdType`); `phone` (`listing_phone_number`,
    length 16, nullable), `phone_shown` (boolean), `telegram` (`listing_telegram_handle`, length 32,
    nullable), `telegram_shown` (boolean). Existing Listing mapping block picks it up (same dir).
  - DBAL types `PhoneNumberType`, `TelegramHandleType` in `…/Doctrine/Type/`, registered as
    `listing_phone_number`, `listing_telegram_handle`. Hydration goes through `fromInput()` on the
    stored canonical form (idempotent — a stored value always re-parses).
  - `DoctrineSellerProfileRepository` (implements the port; does not extend
    `ServiceEntityRepository`).
  - `DbalSellerDrafts`: `findPublished()` → D4's statement; `PublicRow` gains
    `phone: ?string, telegram: ?string`; class docblock's privacy paragraph rewritten (join, never
    select). New `contactsOf(string $sellerId): array{phone: ?string, showPhone: bool, telegram: ?string, showTelegram: bool}`
    for the GET prefill (DBAL, one statement, a malformed id → defaults with no query) — the page
    never reads through the EM (D9).
- **HTTP / UI:**
  - `Infrastructure/Listing/Http/Controller/ProfileController` (moved, D5): `GET /profile` renders the
    form prefilled from `contactsOf()`; `POST /profile` dispatches `ChangeSellerContacts` with the
    session user's id. Form built inline with `createFormBuilder()` (four fields, CSRF on, **no**
    `Length`/`Regex` constraints — the VOs are the only bound, the listing-form convention).
    `InvalidPhoneNumber` → error on `phone`, `InvalidTelegramHandle` → `telegram`,
    `ContactChannelEmpty` → its channel's field; all 422. `UniqueConstraintViolationException` → 409
    root error (D9). Success → flash + 303.
  - `templates/listing/profile.html.twig` replaces `identity/profile.html.twig` (deleted). Status line
    per channel after save: *"Shown on your published listings"* / *"Not shown"*.
  - `templates/listing/show.html.twig`: `section.listing-contact` with `<h2>Contact the seller</h2>`,
    the `tel:` and `https://t.me/` links built from the row (already canonical; Twig escapes), the
    *"hasn't shared"* sentence, the Q3 note. The "no seller data" comment rewritten: *opted-in
    handles only, gated in SQL*.
  - `_listing.scss` (or the existing listing partial): minimal styling for `.listing-contact` —
    additive, stable class names.
- **Async / schedule / external:** none.
- **DI wiring:** `services.yaml` alias `SellerProfileRepository` → `DoctrineSellerProfileRepository`;
  `doctrine.yaml` two `dbal.types` entries. No new mapping block.

## Interface boundary & input contract

| Surface | Accepts | Rejects |
|---|---|---|
| `GET /profile` | signed-in `ROLE_USER` | anonymous → `/login` (target stashed) |
| `POST /profile` | `form[phone]`, `form[show_phone]`, `form[telegram]`, `form[show_telegram]`, `form[_token]`; every other field ignored | bad token 422; invalid values 422 (failure contract); anonymous → `/login` |
| `PhoneNumber::fromInput` | `^(\+\|00)[0-9 -]+$`, ≤ 32 bytes, 7–15 digits, first 1–9 | everything else, including blank (the caller's null) |
| `TelegramHandle::fromInput` | one optional `@`, then Telegram's username pattern, 5–32 | everything else |
| `GET /listings/{id}` | unchanged | unchanged (one 404) |

Seller id: **only** `SecurityUser::id()` from the token. Never a request parameter.

## Data & migrations

- **New table** `listing_seller_profile` (generated by `make migration.make`):
  `seller_id uuid PRIMARY KEY`, `phone varchar(16) NULL`, `phone_shown boolean NOT NULL`,
  `telegram varchar(32) NULL`, `telegram_shown boolean NOT NULL`. No FK (ADR-0009), no CHECK (L-18
  is the aggregate's), no extra index (the join and the prefill are PK lookups).
- **No backfill:** no row = nothing shown (AC-16).
- **No change to `listing_listing`** (L-19).
- **GDPR / erasure:** the row is personal data the seller chose to publish. The future erasure design
  deletes it with the account (ADR-0009's list gains `listing_seller_profile`; ADR-0029 says so).
  Clearing a field nulls it — no history, no soft delete. Never log a handle: the refusals carry no
  input; the known residual is the prod `fingers_crossed` flush writing `doctrine` SQL params to the
  box's container log on a request that ends in an `error` (the existing email footgun — accepted,
  not Sentry).
- **Deploy order:** migrate before (or immediately with) the code — the public page joins the table.

## Test plan

- **Domain unit (no kernel):** `PhoneNumberTest` (AC-1/2, a source scan for `/u`), `TelegramHandleTest`
  (AC-3/4), `SellerProfileTest` (AC-6/7, check-before-assign).
- **Functional (DAMA):** `SellerProfilePageTest` (moved/renamed from Identity's `ProfilePageTest`,
  keeps its anonymous-redirect and no-email/no-role tests; adds AC-8…12, AC-21 with
  `ClearsRateLimiters`); `PublicListingTest` gains AC-13…18 — the AC-22 `seller_id` test is
  **rewritten** to strip the one predicate (AC-14), the account-row scan untouched;
  `SearchIsolationTest` gains `listing_seller_profile` (AC-19); `ListingIsolationTest` unchanged and
  green (AC-20). Race (AC/D9): one test drives two handler calls on a fresh seller through two
  connections, or — simpler — inserts the row under the handler's feet with raw SQL and asserts
  the 409.
- **Performance:** AC-17's statement count only; the join is a PK lookup, no `EXPLAIN` needed.

## Risks / open questions

1. **Telegram's exact rules.** 5–32, `[A-Za-z0-9_]`, starts with a letter are documented; *no trailing
   `_`* and *no `__`* are what the app enforces in practice. Confirm by trying to set such a
   username in Telegram during T1; if Telegram allows either, drop that clause (and its AC-4 case).
2. **Scraping** (Q1): handles are in plain HTML for anyone. Bounded by non-enumerable ids and the
   `/browse` limiter; not mitigated further on purpose (no obfuscation — non-goal).
3. **Impersonation**: unverified handles (Q3).
4. **The deploy window** now covers every public listing page (failure contract).
5. **ADR work (T0):** **new ADR-0029** (D1–D9 with alternatives); amendments to **ADR-0007** (D2),
   **ADR-0015** (D5), **ADR-0019** (D6, and `SellerId` is now also a primary key), **ADR-0021** (D4,
   d.10), **ADR-0009** (erasure list gains the table).
