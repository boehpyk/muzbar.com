# Feature Spec: directory-provider-profile

> The *what & why*. Disposable: it dies once the feature ships and its behaviour lives in tests +
> code. Make it **executable** (measurable, enumerated), not pretty. Must not contradict the
> [Constitution](../../constitution.md) or an accepted ADR.

- **Feature:** `directory-provider-profile`, Phase 3 item **1 of 11** — the `Directory` context's
  first slice (items 2 `directory-rooms-equipment` and 3 `directory-map` build on it)
- **Bounded context(s):** **`Directory`** — **first code in it**: one aggregate, `ServiceProvider`,
  one table `directory_service_provider`. **Identity:** one layout link (the "Add Studio" overlay
  trigger) and one `access_control` line — no Domain/Application change. **No Listing, Catalog,
  Search or Notification change.**
- **Related PRD items:** US-3 (*"create a business profile with coordinates … so that local
  musicians can find my physical location"*), FR-4 (coordinates; the map itself is item 3), §6
  (*"Add Studio" … 1-click social authentication overlay … redirected cleanly to their intended
  action"*), Constitution §4 (`Directory` owns service providers, studios, shops, geo).
- **Governing ADRs:** [ADR-0005](../../adr/0005-auth-oauth2-google-plus-api-keys.md) (roles —
  **amended**: no `ROLE_BUSINESS`, ownership is the permission),
  [ADR-0007](../../adr/0007-persistence-conventions-for-domain-aggregates.md) (XML, DBAL types,
  UUIDv7, whole seconds; `GeoPoint` is the second multi-part VO → an embeddable, per its 2026-11-17
  amendment), [ADR-0008](../../adr/0008-domain-events-recorded-on-the-aggregate.md) (no event here —
  plan D9), [ADR-0009](../../adr/0009-email-verification-tokens-modelled-in-the-domain.md) (owner by
  id, no FK; **amended**: erasure list gains `directory_service_provider`),
  [ADR-0015](../../adr/0015-intended-action-redirect-and-login-overlay.md) (overlay trigger, no GET
  writes — **amended**: `/my-places` protected, "Add Studio" trigger),
  [ADR-0019](../../adr/0019-listing-context-cross-context-ports-leaf-only-under-one-lock-in-two-modes.md)
  d.2 (foreign ids and VOs are local copies), [ADR-0021](../../adr/0021-listing-lifecycle-in-the-aggregate-completeness-on-public-writes-dispatch-after-commit.md)
  (the lifecycle *shape* is copied, not shared; d.10's "never select the owner column"),
  [ADR-0029](../../adr/0029-seller-contact-handles-a-seller-profile-in-listing-derived-on-the-public-read.md)
  (the handle VOs **and** the per-channel consent tick are copied into a business context — cross-reference amendment),
  and **ADR-0036** (new, task T0).
- **Status:** Approved by the owner 2026-12-07 (Q2/Q3/Q5/Q6/Q8 answered the same day)
- **Date:** 2026-12-07

> **What this slice teaches, beyond the feature.**
>
> 1. **A new bounded context starts from nothing and imports nothing.** Directory needs no fact from
>    Catalog, Listing or Identity: the owner's id comes from the session, and that is all. So there
>    is **no cross-context port at all** — the first context since Identity whose Domain stands
>    alone. `DirectoryIsolationTest` proves it from day one.
> 2. **The same shape twice is not a base class.** `ServiceProvider` has `Listing`'s lifecycle
>    (`Draft → Published ⇄ Withdrawn`) and none of its reasons for it: no schema that can change
>    under it, so **publish has no completeness gate** — everything required is required at birth.
>    A shared `Publishable` base would have carried L-13's gate or hidden its absence. Copy the
>    shape, write down the difference.
> 3. **A rule copied into a second context is still that context's rule.** ADR-0029's consent tick
>    (shown ⇒ a handle; display decided in SQL, never copied) is needed here too (Q3, owner): a
>    business may hold a number without publishing it. The VOs *and* the rule are **copied** —
>    contexts never import each other's code — and the copy brings the tick's concurrency lesson
>    with it: once a rule spans two columns, a flush that merges changed columns can split it (D-13).
> 4. **A point is a value, not two numbers.** `GeoPoint` owns the range checks and the rounding, so
>    "latitude 91" or a swapped pair cannot exist anywhere past the form. Stored as two plain
>    `double precision` columns — no PostGIS — because the only reads coming (a bounding box, a
>    radius) are a btree range and a haversine (plan D5).

## Ubiquitous language (this slice)

| Term | Means | Not to be confused with |
|---|---|---|
| **Service provider** (code) / **place** (UI, URLs) | A business with a physical location musicians visit: a studio, a rehearsal space or a shop. The aggregate `ServiceProvider`; the page `/places/{id}`. The code never says "place", the UI never says "service provider". | a listing (gear for sale); a seller profile (a private seller's contact channels) |
| **Owner** | The member who registered the place and alone may change it. `OwnerId`, Directory's local copy of the user's id. | a seller (Listing's word for the same person); `ROLE_BUSINESS` (does not exist in Phase 3) |
| **Kind** | Exactly one of **studio**, **rehearsal space**, **shop**. | a category (Catalog's tree of gear) |
| **Address** | The street address as the owner writes it, one line of text. Shown, never parsed or geocoded. | the point |
| **Point** (`GeoPoint`) | Latitude and longitude in decimal degrees, rounded to 6 places (~0.1 m). Where the pin will go (item 3). | the address; a listing's location (item 4 — Listing's own copy) |
| **Contact channel** | Phone, Telegram, website — each optional, each with its own **"show" tick** (off by default). | a seller's channels (Listing's `SellerProfile`, the original of this shape — ADR-0029); email (never — Constitution §8) |
| **Shown** | The owner's per-channel consent for the handle to appear on the published page. A handle can be held and not shown. | "filled" — a filled, unticked channel is private |
| **Draft / Published / Withdrawn** | The place's status. Only **published** places are public. Nothing returns to draft. | expired (places do not expire — not an ad) |
| **Your places** | `/my-places`, the owner's list of their places, every status. | `/sell/drafts` ("Your listings") |

## User story

As a **studio, rehearsal-space or shop owner** (any signed-in member — no business role), I want
**to create a public page for my place with its kind, name, description, address, coordinates and
the ways to reach me, keep it as a draft until it is ready, publish it, edit it and take it down**
so that **local musicians can find and contact my place** — and, from item 3, see it on the map.

As a **musician** (anonymous or signed in), I want **to open a place's page and see what it is,
where it is and how to reach it** (`tel:`, `t.me`, website).

## In scope

- **"Add Studio"** in the layout nav — the ADR-0015 overlay trigger for guests
  (`/login?_target_path=/my-places/new`, `data-auth-overlay`), a plain link when signed in.
- **`/my-places/new`** (GET form, POST create): kind (radio), name, description, address, latitude,
  longitude (plain number inputs, JS-free), phone, Telegram, website — each with a **"Show on my
  place's page"** checkbox, off by default; buttons **Save draft** and
  **Save and publish**.
- **`/my-places`** — "Your places": every place of the owner (name, kind, status, links to edit and
  to the public page when published), newest first, with a Withdraw button on published places. *(Amended 2026-12-07 at implement: no
  Publish button on the list — publishing is the edit page's **Save and publish**; a list button would
  need a publish route and command of its own. The code won, on purpose.)*
- **`/my-places/{id}/edit`** (GET prefilled, POST revise) — the same form; **Save** and, when not
  published, **Save and publish**. Editing a published place changes the public page at once.
- **`POST /my-places/{id}/withdraw`** — takes a published place down.
- **`/places/{id}`** — the public page of a **published** place: kind, name, address, description,
  coordinates with an "Open in OpenStreetMap" link (an outgoing link, no map, no tiles), the
  **shown** contact channels as links (un-ticking hides a channel on the next view, handle kept), a "provided by the business, not verified by muzbar" note.
- **One 404** on `/places/{id}` for unknown, malformed, draft and withdrawn ids — for everyone,
  the owner included.
- **A cap**: an owner holds at most **10** places, every status counted (Q2).
- **`DirectoryIsolationTest`** (copied from `NotificationIsolationTest`).

## Non-goals (explicit, hold the line)

- **No map, no pin picker, no tiles, no Leaflet** (item 3). No bbox read, no index for one yet.
- **No geocoding** of the address — no runtime geocoding API, ever (roadmap lean); the owner types
  the coordinates (or, from item 3, drops a pin).
- **No rooms, equipment, prices or opening hours** (item 2 for rooms/equipment; hours are not
  planned).
- **No list or search of places for the public** (`/places` index, kind filter — item 3's
  fallback list). This slice's only public surface is one place's page.
- **No featured flag, badge or payment** (items 6–8).
- **No email field and no relay** for places (Constitution §8; a business's own channels suffice).
- **No verification** of channels or of the business.
- **No delete.** Withdraw hides a place; erasure is the GDPR-erasure design's job. A mistaken draft
  stays in "Your places" and counts toward the cap (Q2 — trigger: an owner hitting the cap).
- **No expiry and no renewal** — a business profile is not a 30-day ad (Constitution §4 gives the
  30-day lifecycle to Listing).
- **No owner preview** on `/places/{id}` (Q7). The edit page is the preview.
- **No domain event** (plan D9). **No `ROLE_BUSINESS`** (ADR-0005 amendment).
- **No multi-kind places** (Q6), no IDN website hosts (punycode only — plan D7's ceiling).
- **No rate limiter on create** — the cap and email verification bound it (plan D8).

## Acceptance criteria (the Definition of Done checklist)

Fixture: **Ann** and **Bob**, verified members; Ann owns no place at the start of each test unless
stated. A **valid input** is: kind `studio`, name `Sound Garage`, description `Two rooms.\nBacklined.`,
address `Första Långgatan 12, Göteborg`, latitude `57.699124`, longitude `11.947380`, phone
`+46 31 123 45 67`, Telegram `@soundgarage`, website `https://soundgarage.se/book`.

### Value objects (Domain unit, no kernel)

- [ ] **AC-1 (`GeoPoint` accepted)** — `GeoPoint::fromInput(lat, lng)` accepts `90`/`180`,
      `-90`/`-180`, `0`/`0`, `57.699124`/`11.94738`, `57.7`/`11.9`, `  57.7 `/`11.9` (ASCII spaces
      trimmed); `57.69912449`/`11.94738051` is **rounded** to `57.699124`/`11.947381`; `-0.0000001`
      becomes `0` (never `-0`). `latitude()`/`longitude()` return floats; `equals()` compares both.
- [ ] **AC-2 (`GeoPoint` refused)** — `InvalidGeoPoint` naming **which** coordinate (`latitude` /
      `longitude`, for field mapping) for: `90.000001`, `-90.000001`, `91`, longitude `180.000001`,
      `-181`, a latitude of `120` with longitude `45` (a swapped pair is refused, not swapped back),
      blank, `abc`, `1e1`, `0x1A`, `57,7` (comma), `+57.7`, `.5`, `5.`, `NAN`, `INF`, `"57.7\0"`,
      `"57\xC3"`, full-width `５７.７`, a 33-byte input. The message contains no part of the input.
- [ ] **AC-3 (text VOs)** — `ProviderName`: 2–100 characters after `trim(' ')` (`mb_strlen`:
      100 Cyrillic letters accepted, 101 refused), refuses any `\p{Cc}` (incl. `\t`, `\n`, `\0`) and
      invalid UTF-8; `"Sound Garage\0"` is **refused, not trimmed** (default `trim()` would launder
      it). `ProviderDescription`: 0–5000, `\t\n\r` allowed, other `\p{Cc}` and invalid UTF-8
      refused; empty is `""`. `ProviderAddress`: 3–200, single line (`\p{Cc}` refused).
- [ ] **AC-4 (contact VOs)** — Directory's `PhoneNumber` and `TelegramHandle` accept and refuse
      **exactly** listing's seller-contact-handles AC-1…AC-4 lists (copied as data into Directory's
      tests). `WebsiteUrl` accepts `https://soundgarage.se`, `http://soundgarage.se/book?room=2#top`,
      `HTTPS://Sound-Garage.se`, `soundgarage.se/book` (stored as `https://soundgarage.se/book`),
      `https://studio.example.com:8443/x`, a 200-byte URL; refuses `javascript:alert(1)`,
      `JaVaScRiPt:…`, `data:text/html,…`, `ftp://x.se`, `https://`, `https://localhost`,
      `https://-bad.se`, `https://soundgarage`, `https://sound garage.se`, `https://x.se/"onmouseover=`,
      `https://x.se/<b>`, `https://x.se/\`, `https://bücher.de` (punycode only —
      `https://xn--bcher-kva.de` is accepted), a 201-byte URL, `"https://x.se\0"`, `"https://x.se\n"`. Fixed messages,
      no input echoed.
- [ ] **AC-5 (kind)** — `ProviderKind` has exactly `Studio = 'studio'`, `RehearsalSpace =
      'rehearsal_space'`, `Shop = 'shop'`; the handler maps an unknown string to `InvalidProviderKind`.

### Aggregate (Domain unit)

- [ ] **AC-6 (register)** — `ServiceProvider::register(..., held: 0, ...)` yields a **draft** with
      the given owner, values and no `publishedAt`; contacts may all be null, nothing shown. With `held: 9` it
      succeeds; with `held: 10` and `held: 11` it throws `TooManyServiceProviders` (**D-11**,
      `MAX_PLACES = 10`) and builds nothing.
- [ ] **AC-7 (lifecycle, D-9)** — `publish($ann, $t1)` on a draft → `Published`, `publishedAt = t1`;
      again on a published place → no-op, `publishedAt` stays `t1`; `withdraw($ann)` →
      `Withdrawn`, `publishedAt` kept; `withdraw()` again → no-op; `publish($ann, $t2)` →
      `Published`, `publishedAt = t2`. `withdraw()` on a draft throws `ServiceProviderNotPublished`.
      There is no method that returns a place to `Draft`.
- [ ] **AC-8 (ownership, D-2)** — `revise()`, `publish()` and `withdraw()` by Bob throw `NotTheOwner`
      **before anything else** (Bob's `withdraw()` on Ann's draft is `NotTheOwner`, not
      `ServiceProviderNotPublished`), and change nothing. The owner never changes (D-1: no setter).
- [ ] **AC-9 (revise)** — `revise()` replaces kind, name, description, address, point and all three
      channels with their ticks at once (a null channel clears it), in every status; it never changes
      status or `publishedAt`.
- [ ] **AC-9a (D-8, the L-18 twin)** — `register()` and `revise()` with phone `null` + show ticked
      throw `ContactChannelEmpty::phone()`; likewise `::telegram()`, `::website()`; with several
      wrong, the first in form order (phone → Telegram → website) is thrown; **nothing is assigned**
      when it throws (prior state intact). A handle with its tick off is stored and not shown.

### Application / Feature (real DB, DAMA)

- [ ] **AC-10 (create draft)** — Ann `POST /my-places/new` with the valid input and **Save draft** →
      303 to `/my-places`, flash *"Place saved as a draft."*; one `directory_service_provider` row:
      `owner_id` = Ann's id, `status = 'draft'`, `published_at` NULL, `latitude = 57.699124`,
      `longitude = 11.94738`, `phone = '+46311234567'`, `telegram = 'soundgarage'`,
      `website = 'https://soundgarage.se/book'`, `phone_shown`/`telegram_shown`/`website_shown` as
      ticked, `version = 1`, `id` a UUIDv7. Blank optional fields store `NULL` (description `''`).
- [ ] **AC-11 (create and publish)** — the same with **Save and publish** → 303 to `/places/{id}`,
      flash *"Your place is live."*, `status = 'published'`, `published_at` = the `Clock`'s now; one
      flush, so there is never a moment with a draft row (row count 1, status published).
- [ ] **AC-12 (refusals re-render)** — each refusal in the failure contract → **422**, the form
      re-rendered with Ann's input intact and the error on the named field; **no row written or
      changed**. The **raw submitted string** reaches `GeoPoint::fromInput()` — `57,7` and `1e1` are
      refused with the coordinate message, not a form-type message (proves no numeric transformer
      sits in front of the VO).
- [ ] **AC-13 (cap, D-11)** — with 10 places of Ann's in the database (3 drafts, 4 published,
      3 withdrawn), a create → 422, root error *"You already have 10 places — the most one account
      can hold."*, still 10 rows; Bob can still create.
- [ ] **AC-14 (edit, publish, withdraw)** — Ann edits her published place's name → 303, the public
      page shows the new name on the next GET; Ann's withdraw `POST` → 303 `/my-places`, public page
      404; edit with **Save and publish** → public again with a later `published_at`; withdraw of a
      draft → 303 with flash *"This place is not published."*, nothing changed.
- [ ] **AC-15 (only the owner — one 404)** — Bob's `GET`/`POST /my-places/{ann's id}/edit` and
      `POST …/withdraw` (with a valid CSRF token minted for Bob) → **404**, byte-identical (after
      `ReadsListingPages::normalised()`-style normalisation) to the 404 for an unknown and for a
      malformed id; Ann's row byte-identical afterwards. The owner id comes **only** from the
      session: a POST carrying `owner_id`/`ownerId` = Bob's id from Ann creates **Ann's** place.
- [ ] **AC-16 (anonymous)** — anonymous `GET`/`POST` of `/my-places`, `/my-places/new`,
      `/my-places/{id}/edit` → redirect to `/login` (entry point, target stashed), nothing written.
- [ ] **AC-17 (CSRF)** — the create/edit form with a missing/invalid token → 422 with the form's
      CSRF error; withdraw with a bad token → **403, checked before ownership** (ADR-0021 d.13);
      nothing written.
- [ ] **AC-18 (GETs write nothing)** — `GET /my-places/new`, `GET /my-places`,
      `GET /my-places/{id}/edit`, `GET /places/{id}` issue **no** `INSERT`/`UPDATE`/`DELETE`
      (`QueryRecordingStatement`), and every statement against `directory_service_provider` is a
      `SELECT`. Statement budgets (user refresh excluded): `/my-places` **1**, edit GET **1**,
      new GET **0**.
- [ ] **AC-18a (two tabs — D-13)** — Ann's place has a phone stored, not shown. Two loads happen
      before either save: tab A saves phone kept + shown; tab B saves phone cleared + unshown →
      B gets **409** with the submitted input and root error *"This place was changed in another
      window. Reload the page and save again."*; the row is A's (`phone` set, `phone_shown` true) —
      never `phone_shown = true, phone = NULL`. Driven at the handler level with two loads before
      either save (two EntityManagers), plus one HTTP 409 case. A save on a fresh load after A's
      succeeds.
- [ ] **AC-19 ("Your places")** — lists Ann's places only, newest first (by `id`, UUIDv7), each with
      its status; Bob's page does not contain Ann's place names.

### Public page

- [ ] **AC-20 (shown)** — anonymous `GET /places/{id}` of Ann's published place → 200 with the name
      in `<h1>`, the kind label *"Studio"*, the address, the description with line breaks kept
      (escaped), `href="tel:+46311234567"`, `href="https://t.me/soundgarage"` (text `@soundgarage`),
      `href="https://soundgarage.se/book"` with `rel="nofollow ugc noopener"`, the coordinates
      `57.699124, 11.94738` and an OpenStreetMap link containing `mlat=57.699124&mlon=11.94738`.
      A blank or unshown channel renders no link and no empty label; with none shown, *"This place
      hasn't shared a way to contact it yet."*
- [ ] **AC-20a (consent in SQL — L-19's twin)** — with the phone stored and **not shown**, Telegram
      and website shown: the HTML contains neither `+46311234567` nor `46311234567` nor `311234567`;
      the one public statement names `phone`, `telegram` and `website` **only** inside
      `CASE WHEN phone_shown THEN phone END`, `CASE WHEN telegram_shown THEN telegram END`,
      `CASE WHEN website_shown THEN website END` (a `QueryRecordingStatement` assertion on the SQL
      text, not only the HTML). Ann then un-ticks Telegram → the next `GET` has no Telegram link and
      the row still holds `telegram = 'soundgarage'`; ticking it again shows it without retyping.
- [ ] **AC-21 (one 404, D-10)** — draft, withdrawn, unknown, malformed (`not-a-uuid`, `''`-like
      `%20`, a 37-char string) → **one identical 404** for anonymous, for Bob **and for Ann**; a
      malformed id issues **no** statement. The route has no `requirements`.
- [ ] **AC-22 (privacy, D-12)** — over every SQL statement of the anonymous and the signed-in-as-Ann
      GET (`QueryRecordingStatement`): no statement contains `owner_id` and none selects `*`; the
      HTML contains neither Ann's id nor her email nor any ≥ 4-char string of her `identity_user`
      row (listing-publish AC-22's scan, copied).
- [ ] **AC-23 (budget)** — the public page is **exactly 1** statement (user refresh excluded).
- [ ] **AC-24 (website link safety)** — a stored website is rendered only as an `href` built from the
      VO's canonical string; Twig autoescaping is on (no `|raw` in `directory/` templates — a scan).

### Cross-cutting

- [ ] **AC-25 (context isolation)** — `DirectoryIsolationTest`: nothing under `Domain/Directory` or
      `Application/Directory` references another context (only `Directory\` and `Shared\`);
      `directory_` table names appear only under `Infrastructure/Directory` and `migrations/`;
      nothing under `Infrastructure/Directory` names `identity_`, `listing_`, `catalog_`,
      `notification_` tables; every scan asserts it read > 0 files. `ListingIsolationTest`,
      `CatalogIsolationTest`, `NotificationIsolationTest`, `SearchIsolationTest` stay green.
- [ ] **AC-26 (overlay trigger)** — anonymous layout has exactly one `a[data-auth-overlay]` with
      text *"Add Studio"* whose `href` resolves to `/login` with `_target_path=/my-places/new` (rendered unencoded, like
      "Sell Gear"; compared by `parse_url`/`parse_str` — *amended 2026-12-07 at implement*); signed in, a plain
      link to `/my-places/new` without `data-auth-overlay`. Signing in through it lands on
      `/my-places/new` (`IntendedActionRedirectTest`-style). The existing triggers' tests stay green.
- [ ] **AC-27 (silence)** — every refusal above is a 4xx, never logged at `error` — **except the
      bad-CSRF withdraw 403** *(amended 2026-12-07 at implement: Symfony's `ErrorListener` logs every
      uncaught `AccessDeniedHttpException` at `request.ERROR`, app-wide; Sentry's `before_send` drops it
      as a 4xx and the record carries no handle, which is what the AC protects. The framework won)*;
      `RecordingSentryTransport` stays empty; no log record of a refused request contains the
      submitted phone, Telegram or website.
- [ ] **AC-28 (tests bite)** — each mutation fails a named test (recorded in the commit message):
      - (a) drop D-2 in `revise()` → AC-8 / AC-15
      - (b) check ownership **after** the status in `withdraw()` → AC-8 (Bob on Ann's draft)
      - (c) `publish()` on a published place moves `publishedAt` → AC-7
      - (d) `withdraw()` on a draft allowed → AC-7 / AC-14
      - (e) `findPublished()` without `status = 'published'` → AC-21
      - (f) the public read selects `owner_id` (or `SELECT *`) → AC-22
      - (g) `GeoPoint` range `< 90` instead of `<= 90` → AC-1; `<= 90.000001` → AC-2
      - (h) `GeoPoint` with latitude and longitude ranges swapped → AC-2
      - (i) `GeoPoint` parsing with `is_numeric()`/`(float)` instead of the regex → AC-2 (`1e1`,
        `0x1A`, `.5`)
      - (j) no rounding in `GeoPoint` → AC-1 / AC-10 (stored value)
      - (k) `trim()` with PHP's default list in `ProviderName` → AC-3 (`\0` laundered)
      - (l) D-11 as `>` instead of `>=` → AC-6 / AC-13
      - (m) `countOwnedBy()` counts published only → AC-13
      - (n) owner id read from the request body → AC-15
      - (o) someone else's place → 403 (`AccessDenied`) instead of 404 → AC-15
      - (p) `WebsiteUrl` accepting any scheme → AC-4 (`javascript:`)
      - (q) Directory `PhoneNumber` with `/u` + `\d` → AC-4
      - (r) `GET /my-places/new` or the edit GET persists anything → AC-18
      - (s) "Add Studio" trigger without `data-auth-overlay`, or with a hand-typed target → AC-26
      - (t) a `Domain/Directory` file imports `App\Domain\Listing\ValueObject\PhoneNumber` → AC-25
      - (u) a second statement on the public page (e.g. a separate contacts query) → AC-23
      - (v) blank channel keeps the old value on edit instead of clearing → AC-9 / AC-14
      - (w) the cap check dropped from `register()` → AC-6 / AC-13
      - (x) drop D-8 (shown ⇒ handle) in `register()`/`revise()`, or assign before checking it →
        AC-9a / AC-12
      - (y) the public read selects a handle unconditionally (no `CASE`, or a PHP `if` on the raw
        value), or gates one channel on another's flag → AC-20a
      - (z) a `*_shown` tick not persisted (mapping or handler drops it), or un-ticking not hiding →
        AC-10 / AC-20a
      - (aa) drop the `version` field (plain last-flush-wins) → AC-18a
- [ ] **AC-29** — `make check` green, `make test` passes **twice in a row**, Deptrac 0 violations with
      `--fail-on-uncovered`, `make migration.make` empty after T8, CI-mode run
      (`php -d zend.assertions=-1 vendor/bin/phpunit`) green.

---

## Failure contract

| Condition | Expected behaviour | Kind |
|---|---|---|
| Name out of range / control chars / invalid UTF-8 | `InvalidProviderName` → 422 on `name`: *"Enter a name of 2–100 characters."* / *"The name contains characters that aren't allowed."* | user error |
| Description too long / control chars | `InvalidProviderDescription` → 422 on `description`: *"Keep the description under 5,000 characters."* / *"The description contains characters that aren't allowed."* | user error |
| Address out of range / control chars | `InvalidProviderAddress` → 422 on `address`: *"Enter the address on one line, 3–200 characters."* | user error |
| Latitude invalid | `InvalidGeoPoint::latitude()` → 422 on `latitude`: *"Enter a latitude between -90 and 90 in decimal degrees, e.g. 57.699124."* | user error |
| Longitude invalid | `InvalidGeoPoint::longitude()` → 422 on `longitude`: *"Enter a longitude between -180 and 180 in decimal degrees, e.g. 11.947380."* | user error |
| Unknown kind (tampered radio) | The `ChoiceType` refuses first → 422 on `kind`: *"Choose studio, rehearsal space or shop."* (the handler's `InvalidProviderKind` maps to the same text) | tampering |
| Invalid phone / Telegram | Directory's `InvalidPhoneNumber` / `InvalidTelegramHandle` → 422 with ADR-0029's wording | user error |
| Invalid website | `InvalidWebsiteUrl` → 422 on `website`: *"Enter a web address starting with https:// — e.g. https://example.com."* | user error |
| "Show" ticked on a blank channel | `ContactChannelEmpty` → 422 on that field: *"Enter a phone number to show it."* / *"Enter a Telegram username to show it."* / *"Enter a web address to show it."* Nothing written. | user error |
| Several errors at once | Parsed in form order (kind, name, description, address, latitude, longitude, phone, Telegram, website, then D-8's ticks); the **first** refusal is reported — one per round trip, the listing-form precedent | by design |
| 11th place | `TooManyServiceProviders` → 422 root error *"You already have 10 places — the most one account can hold."*; nothing written | limit |
| Two creates racing at 9 places | Both may pass the count → 11 places (D-11 decided on a fact, no lock — `ponytail:` at the call site). Only a member racing themselves can do it. | accepted |
| Someone else's / unknown / malformed id on an owner route | 404, identical for all three; never 403 (would also overwrite the stashed target path — the listing-wizard footgun) | authz |
| Withdraw a draft | `ServiceProviderNotPublished` → 303 `/my-places`, flash *"This place is not published."* | user error |
| Bad CSRF on the form | 422, form CSRF error | tampering |
| Bad CSRF on withdraw | 403 before ownership (ADR-0021 d.13) | tampering |
| Anonymous on `/my-places…` | Entry point → `/login`, target stashed (ADR-0015) | authz |
| Two tabs edit one place, both loaded before either saved | The second save fails Doctrine's version check → **409**, form re-rendered from the submitted input (never through the closed EM), root error *"This place was changed in another window. Reload the page and save again."*; the first save stands (plan D10, D-13) | concurrency |
| Two tabs, the second loaded after the first saved | Ordinary save; the second form's values win wholesale | concurrency |
| Draft / withdrawn / unknown / malformed on `/places/{id}` | One 404 for everyone, owner included | by design |
| Owner account deleted (future) | Row orphaned (no FK, ADR-0009); the erasure design deletes it | deferred |
| Deploy window: code before migration | `/places/{id}` and `/my-places…` 500 until `migrate` (seconds); every other page unaffected. Migrate first. | deploy |
| Postgres down | The usual 500 | dependency |

---

## Open questions for the owner

Each has a recommended default; the plan is written to the default. **Q2, Q3, Q5, Q6 and Q8 answered by the owner 2026-12-07 — no open questions left**; the rest resolve the roadmap's plan questions.

- **Q1 — Published on save, or a draft/publish step?** **Recommend: L-12's lifecycle,
  `Draft → Published ⇄ Withdrawn`**, with *Save draft* / *Save and publish* on both forms (one
  click to go live, as `/sell`). Draft earns its keep from item 2: an owner adds rooms before going
  public. Withdraw is the only way to take a page down (there is no delete). **Unlike Listing,
  publish checks nothing but ownership** — every required field is required at birth (plan D3).
- **Q2 — One place per user or many?** **Recommend: many, capped at 10, every status counted**
  (a withdrawn place still counts — otherwise withdraw-and-create bypasses the cap). Decided by the
  aggregate on a count, **no lock** (N-5's precedent: only a member racing themselves can overshoot
  by one). **Owner 2026-12-07: 10.** More places will cost money — a Billing-phase concern; `MAX_PLACES` is the free allowance, not a forever limit.
- **Q3 — Contact channels: a "show" tick per channel (ADR-0029), or filled = shown?**
  Planner recommended filled = shown. **Owner 2026-12-07: a show tick per channel** (ADR-0029's
  shape) — phone, Telegram and website each get a "Show on my place's page" checkbox, off by
  default; shown ⇒ a handle (D-8); display decided in SQL; un-ticking hides at once, handle kept.
- **Q4 — Reuse Listing's `PhoneNumber`/`TelegramHandle`?** Contexts never import each other's VOs
  (ADR-0019 d.2). **Recommend: copy both into `Domain/Directory/ValueObject`** with their own
  exceptions, DBAL types and tests — no mirror test: unlike `Currency` (Search reads Listing's
  column), these rules belong to two owners and may diverge on purpose (a business may one day want
  an extension number). Rejected: a shared `PhoneNumberShape` trait (`UuidIdShape`'s precedent fits
  an identity convention, not a business rule) — plan D6.
- **Q5 — A website channel?** **Recommend: yes** — booking happens on the business's site (PRD §7:
  "booked a room externally"). `http`/`https` only, scheme added when missing, ASCII hosts
  (punycode for IDN), ≤ 200 bytes, rendered `rel="nofollow ugc noopener"`. **Owner 2026-12-07: yes.**
- **Q6 — One kind per place, or several?** **Recommend: one.** A studio that also rents rehearsal
  rooms picks its main kind; item 2's rooms can say more. Several kinds is a set column and a
  harder item-3 filter. **Owner 2026-12-07: one kind.** A business that is also another kind adds a second place of that kind (it counts toward the cap).
- **Q7 — May the owner preview a draft at `/places/{id}`?** **Recommend: no** — one 404 for
  everyone (listing-publish Q5's precedent); the edit page shows everything that will be public.
- **Q8 — `Role::Business`.** The ADR-0005 amendment records "no `ROLE_BUSINESS` in Phase 3; ownership
  is the permission". **Recommend: leave the enum case in this slice** — deleting it is a data
  question (a stored `ROLE_BUSINESS` would stop that user loading) and not this slice's subject.
  **Owner 2026-12-07: leave it.** *Later, optionally: run* `SELECT count(*) FROM identity_user WHERE roles::text LIKE '%ROLE_BUSINESS%'` *on the
  box; if 0, a one-commit fix PR deletes the case and `grant-role`'s acceptance of it.*
- **Q9 — Address required? Coordinates required?** **Recommend: both required at creation** — a
  place is a physical location (US-3); the address tells a musician where to go, the point is what
  item 3 maps. A nullable point would need a nullable embeddable (Doctrine hydrates it as an object
  of nulls — a `TypeError` on a readonly VO) and a publish gate. Owner pages use the prefix
  **`/my-places`** (anchored rule), because `^/places/` must stay public.
