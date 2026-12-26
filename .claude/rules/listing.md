---
paths:
  - "src/src/*/Listing/**"
  - "src/src/Infrastructure/Scheduling/**"
  - "src/src/Infrastructure/Identity/Integration/**"
  - "src/templates/listing/**"
  - "src/templates/email/**"
  - "src/tests/**/Listing/**"
---

# Listing: values, publish, contact, relay, expiry, reminders, location

- **The repository is the only writer of attribute values.** `listing_attribute_value` is unmapped:
  an EntityManager flush, a Foundry `create()` or any other save that skips
  `DoctrineListingRepository::save()` persists **none**, silently. `ListingFactory::withValues()`
  revises through the aggregate and saves through the repository; do likewise. Reads come from the
  `postLoad` listener (`ListingAttributeValuesLoader`) — skip it and the property is uninitialised
  (loud). That is **one SELECT per hydrated `Listing`**: list pages read through DBAL, never by
  hydrating aggregates in bulk (N+1).
- **Two saves of one listing share the tree lock, so `writeValues()` locks the listing row
  (`FOR UPDATE`) before its delete-and-reinsert** — without it the second INSERT dies on 23505. Do
  not drop it because the flush's `UPDATE` "already locks the row": that only happens because
  `revise()` swaps VO instances, which Doctrine compares by identity.
- **`ReviseListing::$attributes` has no default on purpose** — a revise replaces the whole set, so
  `[]` clears every value; a caller must say so.
- **`listing_attribute_value` is invisible to every Doctrine safety net** — unmapped *and* excluded by
  `doctrine.dbal.schema_filter`, so `make migration.make` and `schema:validate` see nothing. AC-6's
  `information_schema`/`pg_constraint` test is its **only** shape guard: any column change is a
  hand-written migration **plus** an AC-6 update.
- **Dispatch after `holdSteady()` returns, never inside it.** Inside the closure the save is flushed
  but **not committed** — a listener would act on a publish a later rollback undoes (and a mail
  already sent cannot be rolled back). The handler `return`s `$listing->releaseEvents()` from the closure and
  dispatches outside (ADR-0021 d.5, ADR-0008 amendment: *"after save" means after the transaction
  that holds it commits*). A crash between commit and dispatch loses the event — accepted, no
  listener yet. `CategoryTreeLockTest` records whether the lock was held at dispatch (mutation (i) —
  **its only catcher**).
- **`required` is never retroactive — do not add a sweep.** L-13 is checked only on writes that are
  or make a listing public, so an admin marking an attribute required (or narrowing bounds) leaves
  every published listing untouched until its seller's next save. That is the owner's decision
  (D11.2), not a gap: a job that re-checks, unpublishes or flags published listings is a new
  decision, not a fix. Drafts and withdrawn listings never check it (L-11).
- **The public read never selects `seller_id`** — `DbalSellerDrafts::findPublished()` names its
  columns, and `PublicListingTest` asserts the *SQL* (via `QueryRecordingStatement`), not just the
  HTML (mutation (l) — **its only catcher**). Not "selected and not rendered": a column the page
  never read is one no template change can leak. Contact channels are their own slice.
- **`/listings/{id}` has one 404** for draft, withdrawn, unknown and malformed ids, for everyone
  including the seller (no preview), and **no route `requirements`** (a route-level 404 differs).
  The status filter is in SQL, never PHP (mutation (k)). A malformed id issues no query.
- **`published_at`'s introspected default is `NULL::timestamp with time zone`**, not a literal
  `NULL`; a shape test accepts both.

**Seller contact handles** ([ADR-0029](../../docs/adr/0029-seller-contact-handles-a-seller-profile-in-listing-derived-on-the-public-read.md)):

- **The public read names `seller_id` exactly once — in `p.seller_id = l.seller_id`.** Never in a
  select list, a `WHERE`, or PHP. `PublicListingTest` strips that one string and asserts nothing
  else names it. The opt-in is decided **in SQL** (`CASE WHEN p.phone_shown THEN p.phone END`),
  never by a PHP `if` on a raw handle. `LEFT JOIN`: a seller with no row still has a page.
- **Handles are derived, never copied** onto `listing_listing`. A sync job or a denormalised column
  would make consent withdrawal late. Every public listing page now joins the table — migrate before
  or with the code.
- **`trim($raw, ' ')`, never `trim()`** — the default list eats `\0`, laundering `"bassmax\0"` into a
  valid handle. Same reason the profile form has **`trim: false`** (Symfony's form trim strips
  control characters). Regexes carry **`/D`** (else `$` matches before a trailing `\n`) and **no
  `/u`** (ASCII whitelist refuses non-ASCII digits by construction).
- **The profile form has `allow_extra_fields: true`** so a posted `seller_id` is ignored rather than
  422-ing the save; the seller id comes **only** from the session (L-20).
- **A new channel = a VO + a column pair + one `CASE`** in `findPublished()` + `contactsOf()`. Never a
  domain event carrying a handle (PII in every listener and queue row).
- **`listing_seller_profile` is on the erasure list** (ADR-0009 amendment); no FK, orphans possible.
- **A later profile save is one full-row `UPDATE` of all four columns, never a flush.** A flush names
  only the changed columns and `find()` → `save()` holds no lock, so two tabs merged into
  `phone_shown = true, phone = NULL` (L-18 broken in the row). Found by `/verify`; the adapter
  detaches after the write. The first save still INSERTs through the EM (the 409 race needs it).

**The seller-contact relay** ([ADR-0030](../../docs/adr/0030-seller-contact-relay-an-enquiry-in-listing-relayed-through-a-port-that-delivers.md)):

- **The message text is never stored, logged, or put in an event** — command → `Relay` → mail body.
  `listing_enquiry` has no text column (`RelayPrivacyTest` checks `information_schema`). Its only
  residual is the queue: `messenger_messages` until delivered, `failed` forever (ADR-0010 amendment).
- **Addresses exist only inside `RelayForListing`.** Never add a port that *returns* an address;
  nothing under `Domain/Listing`, `Application/Listing` or `Infrastructure/Listing` reads
  `identity_user`. `spam-reports` prints ids only.
- **The enquiry mail has no `Reply-To`; the answer mail's `Reply-To` is the seller.** Swapping or
  "adding the obvious Reply-To" leaks the buyer — mutations (f)/(h).
- **Send saves then relays; answer relays then saves.** Each call site names the other. Never
  "align" them: a saved `answered_at` with no mail would make L-24 refuse every retry.
- **`firstMessage()` vs `fromString()` — never align them.** The enquiry's door refuses links; the
  answer is exempt on purpose (spam flows buyer → seller). The controller pre-parses with
  `firstMessage()` so a refused text costs no limiter token, which hides the handler's own choice
  from HTTP tests — `EnquiryHandlersTest` is what catches it (mutation (y)).
- **`LINK_TLDS` leaves English-word TLDs out on purpose** (`to no it us by so at is`); growing it is
  one line, any-letters is a rejected alternative (`great.Thanks`).
- **Three limiters, keyed by user/listing id, never IP, in the order hourly → daily → listing, after
  the published check, a valid form and the L-22 pre-check.** Not raised in the test env — tests exhaust them.
  **Every refusal beside a limiter asserts "costs no token"** — AC-9 lacked it, so an own-listing
  retry drained the listing bucket and 429'd every buyer (found by `/verify`).
- **A report triggers nothing** — no mail, no event, no threshold. Suspension is a future Identity
  slice that may read the facts.
- **The "Message the seller" link lives outside `article.listing`** (`aside.listing-relay`), so the
  article stays byte-identical for every viewer (`PublicListingTest`, mutation (u)).
- **The enquiry page empties `{% block analytics %}`** (its URL names a private conversation); the
  contact page keeps it (public listing id only).
- **`/enquiries/{id}` 404s for everyone but the seller, by SQL** (`enquiryFor()` filters
  `seller_id`) — so dropping L-23 in the aggregate is visible only to `EnquiryTest` (mutation (d)).
- **The framework's `security` channel logs the signed-in user's email at debug on every request.**
  A "no address in any log" test scans what can leave the box (the `app` channel, warning+), as
  `GoogleSignInPrivacyTest` does; the message text is scanned everywhere.

**Listing expiry** ([ADR-0031](../../docs/adr/0031-listing-expiry-a-predicate-on-a-stored-instant-renew-rechecks-like-publish.md)):

- **Expired is a predicate, never a status or a job.** No `ListingStatus::Expired`, no sweep, no
  flag column. A late job would leave gear public; a comparison cannot be late.
- **`:now` comes from `Clock`, bound as a parameter — never `now()`/`CURRENT_TIMESTAMP`** in any read
  (the AC-16 scans; the migration's backfill is the one exception). Read it **once** per request.
- **Live at the expiry second:** `expires_at >= :now`, `isLiveAt()` is `$now <= $expiresAt`. Test both
  sides of every boundary.
- **Every new public reader adds the predicate** (a sitemap, a feed, Phase 3's API, item 14's
  matching) — there are four copies today (the renewal selection is the fourth) and nothing else
  will notice a fifth missing one.
- **An "expired" flag is `(expires_at >= :now) IS NOT TRUE`, never `expires_at < :now`** — the
  latter is NULL for a NULL expiry, so it disagrees with the live predicate (found by `/verify`).
- **Never move `published_at` on renew** — that turns renew into a free bump (a paid feature later).
- **Catalog's guards stay blind to expiry** (C-23…C-26) — an expired listing can be renewed.

**Renewal reminders** ([ADR-0032](../../docs/adr/0032-renewal-reminders-on-scheduler-a-claim-then-mail-in-one-transaction.md);
runbook docs/infrastructure.md §*Listing: renewal reminders*):

- **A system write of a `Listing` is a claim, never `save()`.** `saveRenewalReminder()` is the only
  writer of `renewal_reminded_for`: `UPDATE … WHERE status = 'published' AND expires_at = :for AND
  renewal_reminded_for IS DISTINCT FROM :for`, `rowCount() === 1`, then detach. The job loads a
  listing without excluding its seller, so a `save()` would revert their concurrent edit (mutation
  (h)). A future job that writes a listing follows the same shape (ADR-0019 amendment).
- **Claim, then mail, both inside `holdSteady()`.** Atomic only because `async` is
  `doctrine://default` — the enqueue is an `INSERT` in the claim's transaction. **If `async` ever
  leaves PostgreSQL, re-read the call site**: the order then keeps the leftover benign (one duplicate
  mail), not absent. Never mail first (a raced renew gets a wrong mail) and never outside the closure.
- **The recurring message needs its `from` anchor.** The worker restarts hourly (`--time-limit=3600`)
  and an unanchored `every('1 hour')` counts from each start, so it would never fire. Not stateful, no
  `processOnlyLastMissedRun`: the selection is "due and not reminded", so the next tick catches up.
- **Delete the Flex recipe's `src/Schedule.php` after any `symfony/scheduler` recipe update** — it is
  namespace `App`, outside the layers (Deptrac `--fail-on-uncovered` fails), and a second schedule
  named `default`.
- **`DefaultScheduleTest` is the schedule's only guard** (one message, that command, :23 UTC, worker
  consumes `scheduler_default` before `async`). identity-challenge-pruning's AC-35 ("Scheduler is not
  installed") was retired in T9 with ADR-0012 d.5's amendment. Its compose check **skips inside the
  dev container** (`docker-compose.yml` is outside `src/`); CI reads it.
- **The `renewal_reminders` Monolog channel rides the `pruning` handler** and is excluded from `main`
  in test and prod — the same silent-INFO trap. A new job channel needs both edits.
- **The selection is the fourth copy of "live"**, bound `:now`/`:due_by` from one `Clock` read per run
  (`ListingIsolationTest`'s clock scan now covers `DoctrineListingRepository.php`). Selection and the
  health count share one SQL fragment, `DUE_FOR_REMINDER` — never fork it.
- **Stopping `messenger-worker` stops reminders as well as mail.** No index on the selection
  (`ponytail:` names the partial index); one poison row aborts the run until fixed (`ponytail:`).

**Listing location** ([ADR-0039](../../docs/adr/0039-listing-location-a-grid-area-snapped-in-the-domain-optional-two-nullable-doubles.md)):

- **Blank = clear covers the location.** Revise replaces it, so the edit page pre-fills the stored
  area; a new writer (the API, an import) sends it back or clears it on purpose (AC-13, mutation (l)).
- **Never store, log or echo the exact pin.** Only `Location::fromInput()` sees it; `InvalidLocation`
  messages are fixed. Readers show the stored columns as they are — never re-snap or compute in PHP.
- **Snap with `round()`, never `floor()`** — `59.35 / 0.05` is `1186.9999…`, so `floor` moves the
  area a cell south on every save. Keep the outer `round(…, 2)` (float noise) and `+ 0.0` (`-0`).
- **A Stimulus writer inside a Live Component dispatches `change`** after writing (`.value =` fires
  nothing; the next morph reverts it), ignores its own event (the `writing` flag), and marks the DOM
  it owns `data-live-ignore`. `PinPickerScanTest` and `ListingFormLocationScanTest` pin both.
- **The `Location`/`GeoPoint` grammar is pinned byte-for-byte by `PinPickerScanTest`** — change both
  (and the picker) in one PR.
- **The CHECK `chk_listing_listing_location_pair` reaches PHP as a generic `DriverException`**
  (SQLSTATE 23514 — DBAL has no subclass for it); assert `getSQLState()`. It is invisible to
  `schema:validate`; `ListingLocationSchemaTest` is its guard.
- **Every listing form now has a location fieldset** — select `fieldset.listing-form-details`, never a
  bare `fieldset` (four tests silently matched the new one).
- **Migrate before or with the code** (`Version20261211214307`); rolling it back drops every area.

**Listing photos** ([ADR-0047](../../docs/adr/0047-listing-photos-values-on-the-listing-changed-under-a-row-lock-erasure-deletes-files-first.md);
files: [media](./media.md)):

- **Photos are changed only on a listing from `getLocked()` and written only by `savePhotos()`** (one column, then
  detach), both inside `holdSteady()`. The row lock is what makes the cap of 5 true (L-39): nothing else checks it.
- **A lock protects only what is read after it.** A plain `find()` of a loaded listing returns the old copy under a good
  lock; a locking `find()` refreshes it, but for a **deleted** row returns the old copy instead of null. So
  `getLocked()` runs `lockRow()` first, then `find(…, PESSIMISTIC_WRITE)`. Keep both halves.
- **`$photos` is replaced, never mutated, and only the photo methods assign it.** That is why an ordinary save of an older
  copy never names the column, and why a photo survives a concurrent edit.
- **Decode before the lock** (`keep()` outside `holdSteady()`), **discard after the commit** (outside again), and only a
  `\DomainException` proves that nothing was committed: any other failure leaves the new files to the sweep.
- **A photo change changes nothing else** (L-40): no gate, no event, no date. Moving `published_at` would be a free bump.
- **Photos are allowed in every status, taken down included**: the seller must be able to remove the offending one.
- **`photos` is read by Search** (`l.photos->0`, `PostgresSearch`) and by the sweep (`p->>'key'`): the JSON keys are frozen.
- **The edit page has two forms**: select `form[name="listing_form"]`, never the first `form`.
