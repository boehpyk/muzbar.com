# Task List: directory-provider-profile

> Ordered, small tasks in DDD canonical order. Each should be reviewable in < 5 minutes and is one
> commit on `feature/directory-provider-profile`. Run `make check` before each commit. Check off as
> you go.

**Status:** Approved by the owner 2026-12-07 (Q2/Q3/Q5/Q6/Q8 answered the same day).

**Rules for the whole slice:**
- Nothing under `Domain/Directory` or `Application/Directory` references another context — only
  `Directory\` and `Shared\`. **Copy** `PhoneNumber`/`TelegramHandle`; never import Listing's.
- **No base class, trait or shared enum with `Listing`** for the lifecycle (plan D3). The docblock
  says why publish has no gate.
- **No public read selects `owner_id`**; the status filter is in SQL; one 404 for everything not
  public, owner included. Someone else's place on an owner route is 404, never 403.
- **A handle reaches PHP on a public read only through `CASE WHEN *_shown`** (D-8); un-ticking
  hides, never deletes. The `version` column (D-13) is never removed to "simplify".
- Owner id from the session only. No GET writes. No VO, exception or log line echoes input.
- `trim($x, <explicit list>)`, never PHP's default; regexes `/D`; whitelists without `/u`;
  `trim: false` on every form text field.

## Decisions & prerequisites
- [x] **T0:** `/adr` → **ADR-0036** (plan D1–D12, alternatives, consequences) + dated amendments to
      ADR-0005 (no `ROLE_BUSINESS`), ADR-0009 (erasure list, `OwnerId`), ADR-0015 (`/my-places`,
      "Add Studio"), ADR-0029 (cross-reference: same tick shape copied, D6; version vs full-row
      `UPDATE`, D10). No code.

## Domain — `Directory`
- [x] **T1:** `ServiceProviderId`, `OwnerId` (`UuidIdShape` + own exceptions); `ProviderKind`
      (with `label()`), `ProviderStatus` enums.
- [x] **T2:** `ProviderName`, `ProviderDescription`, `ProviderAddress` + exceptions (explicit trim
      lists, `\p{Cc}` rules, `MAX_LENGTH` constants).
- [x] **T3:** `GeoPoint` + `InvalidGeoPoint` (`::latitude()`/`::longitude()`, `coordinate()`):
      decimal regex, ≤ 32 bytes, ranges inclusive, latitude first, `round(…, 6) + 0.0`.
- [x] **T4:** Copy `PhoneNumber`, `TelegramHandle` (+ exceptions) into Directory, docblocks naming
      the twin; new `WebsiteUrl` + `InvalidWebsiteUrl` (plan D7); `ContactChannelEmpty` (copied,
      + `::website()`).
- [x] **T5:** `ServiceProvider` aggregate (`register()` with D-11, `revise()`, `publish()`,
      `withdraw()`, readers; D-2 first everywhere; D-8 for all three channels before any assignment;
      `private int $version` with its docblock) + `NotTheOwner`, `ServiceProviderNotFound`,
      `ServiceProviderNotPublished`, `TooManyServiceProviders`; docblock with D-1…D-12.
- [x] **T6:** Port `ServiceProviderRepository` (`nextIdentity`, `find`, `save`, `countOwnedBy`).

## Application
- [x] **T7:** `RegisterServiceProvider`/`ReviseServiceProvider`/`WithdrawServiceProvider` (no
      defaults) + handlers (parse in form order, blank channel → null, `ponytail:` at the count,
      "no `holdSteady()`" comment, publish in the same flush; three ticks, no defaults).

## Infrastructure
- [x] **T8:** Eight DBAL types + `GeoPoint.orm.xml` embeddable + `ServiceProvider.orm.xml` +
      `doctrine.yaml` (two mapping blocks, types) + `DoctrineServiceProviderRepository` +
      `services.yaml` alias; `make migration.make` → `directory_service_provider` with
      `idx_directory_service_provider_owner`; migrate dev + test; a second `migration.make` is empty.
      Mapping includes the three `*_shown` booleans and `version` (`version="true"`).
      Persistence round-trip test lands here (readonly embeddable proof, ADR-0007 amendment 3).
- [x] **T9:** `DbalPlaces` — `findPublished()` (named columns, one `CASE WHEN *_shown` per channel,
      `status = 'published'`, malformed → no statement), `ownedBy()`, `findOwned()`; one `@phpstan-type` per shape.
- [x] **T10:** `ServiceProviderFormType` (a "Show on my place's page" checkbox beside each channel,
      expanded kind, `TextType` coordinates rendered
      `type=number step=any`, `trim: false`, no constraints, `allow_extra_fields`, save/publish).
- [x] **T11:** `MyPlacesController` (list, new, edit, withdraw; exception → field mapping; 404 for
      not-own; withdraw CSRF 403 first; `ContactChannelEmpty` → field; `OptimisticLockException` → 409
      re-rendered from submitted data) + `directory/mine.html.twig`, `directory/form.html.twig` +
      `security.yaml` anchored `^/my-places(/|$)`.
- [x] **T12:** `PlaceController` + `directory/show.html.twig` (contacts, not-verified note, OSM link,
      coordinates, escaped `nl2br`) + `_directory.scss`.
- [x] **T13:** "Add Studio" in `base.html.twig`'s `auth_nav` (overlay trigger for guests, plain link
      signed in).

## Tests (qa)
- [ ] **T14:** Domain unit — `GeoPointTest`, the three text-VO tests, Directory `PhoneNumberTest` /
      `TelegramHandleTest` (seller-contact-handles' lists as data), `WebsiteUrlTest`,
      `ServiceProviderTest` (AC-1…AC-9a); `UuidIdShapeTest` ring +2.
- [ ] **T15:** `DirectoryIsolationTest` (copied from `NotificationIsolationTest`; AC-25) + a
      `|raw` scan over `templates/directory/` (AC-24).
- [ ] **T16:** `DirectoryFactory` (through `register()`/`publish()`, saved via the repository) +
      `MyPlacesTest` (AC-10…AC-19, AC-18a's two-EntityManager race + HTTP 409, AC-27).
- [ ] **T17:** `PublicPlaceTest` (AC-20…AC-23, AC-20a: `CASE` in the SQL text, un-tick hides, one 404 incl. owner, `owner_id`
      never in SQL, exactly 1 statement) + `LoginOverlayMarkupTest`/intended-action case (AC-26).
- [ ] **T18:** Mutations (a)–(aa) from AC-28, each run and recorded in the commit message.

## Docs
- [ ] **T19:** `CLAUDE.md` status entry + a short "Directory" footgun block (*no cross-context port;
      copied VOs and the copied tick; the `version` guard instead of a full-row `UPDATE` (D10); `GeoPoint` decimal-only, rounded, never
      nullable; owner routes under `/my-places`, 404 not 403; `owner_id` never selected publicly;
      erasure list*); `docs/roadmap.md` item 1 ticked with a one-line summary; `FORboehpyk.md`
      chapter (*a context that imports nothing; the same lifecycle twice without a base class; a
      copied two-column rule, and why a version beat the full-row `UPDATE` here*).

## Verify
- [ ] **T20:** `/verify` → reviewer PASS, AC-1…AC-29 (incl. AC-9a, AC-18a, AC-20a) checked, `make test` twice, CI-mode run green.
