# Feature Spec: admin-moderation

> The *what & why*. Disposable — this dies once the feature ships and its behaviour lives in tests +
> code. Must not contradict the [Constitution](../../../constitution.md) or an accepted ADR.

- **Feature:** admin-moderation — admin pages for places and listings: browse, inspect, **take down**, reinstate
- **Bounded context(s):** `Directory` (`ServiceProvider`), `Listing` (`Listing`); a UI read of `Catalog`'s
  read model (`DbalCategoryOutline`) on the listing detail page. Identity untouched.
- **Related PRD items:** PRD §2 persona *Admin* ("complete global system moderation"); US-3/FR-4 (places), US-2 (listings)
- **Status:** Approved 2026-12-21 (owner answers to the plan's Q1–Q5: every lean accepted — `TakenDown` blocks re-publishing, "Take down", when not who, no mail, no reason, withdrawn items can be taken down); implemented 2026-12-21
- **Date:** 2026-12-21
- **Slice order (owner scope addition, 2026-12-21):** this is slice **1 of 3** of the admin work.
  `admin-users` (browse / create / edit accounts, [spec](../../admin-users/feature-spec.md)) and
  `identity-erasure` (delete a user and everything they own, [spec](../../identity-erasure/feature-spec.md))
  follow, in that order. Each is deployable on its own; see *Why three slices* at the end.

## Ubiquitous language (this slice)

| Term | Means | Not to be confused with |
|---|---|---|
| **Take down** | A moderator's act: a published (or withdrawn) place or listing stops being public and its owner can no longer publish it. Status `TakenDown`. | **Withdraw** — the owner's own act, which the owner may undo by publishing again. The owner asked for "withdraw"; the Domain needs a second word because the two acts have different rules (Q1). |
| **Taken down** | The status after a take-down. Not public (one 404, like withdrawn). Editable by the owner, never publishable by them. | *Deleted* — nothing is deleted; *expired* — a predicate on a published listing, not a status. |
| **Reinstate** | A moderator's undo of a take-down: `TakenDown → Withdrawn`. The owner decides whether to publish again. | *Publish* — a moderator **never** makes anything public (L-38 / D-25). |
| **Moderator** | Whoever holds `ROLE_ADMIN` (ADR-0005). The Domain has no "moderator" type: the role is checked at the door, the aggregate only knows the act. | *Owner / seller* — the relationship the aggregate checks (D-2, L-6). |
| **Place** | UI word for a `ServiceProvider` (ADR-0036). | — |

## User story

As the **admin**, I want to see every place and every listing on muzbar — filtered, paged, inspectable —
and take down one that must not be public, **without its owner being able to put it straight back**,
so that I can moderate the site; and I want to undo a take-down made by mistake.

## In scope

- `GET /admin/places` — every place, every status. Filters: `kind` (one menu link per `ProviderKind`,
  like Articles' per-kind links), `status`, `owner` (an owner id). 20 per page, newest first.
- `GET /admin/places/{id}` — the place as stored (public fields only — see AC-12), its status, dates, owner id,
  rooms, a link to `/places/{id}` when published.
- `GET /admin/listings` — every listing, every status. Filters: `status`, `seller` (a seller id). 20 per
  page, newest first; an **Expired** flag on published listings past `expires_at`.
- `GET /admin/listings/{id}` — the listing as stored, its category path, status, dates, seller id, a
  link to `/listings/{id}` when live.
- `POST …/{id}/take-down` and `POST …/{id}/reinstate` for both, with CSRF.
- The owner's side of `TakenDown`: "Your places" / "Your listings" show it, offer no publish, renew or
  withdraw for it; publishing it is refused everywhere.
- The admin menu gains **Directory** (All places + Studio / Rehearsal space / Shop) and **Listings** (All listings).

## Non-goals (explicit — hold the line)

- **No owner notification** (no mail, no event) — the owner sees the status on their own page.
  Follow-up `moderation-notice` (Q3).
- **No reason / note field** on a take-down (Q4). No take-down history beyond the last instant.
- **No "who" in the audit trail** — only `taken_down_at` (one admin today; see technical plan D4, Q2).
- **No admin edit** of a place's or listing's content, no admin publish, no admin delete (deleting
  belongs to `identity-erasure`).
- **No email on these pages** — owner/seller is shown by id (emails are Identity's; `admin-users`
  adds the link from the id to the account page).
- No attribute values on the admin listing page (the public page shows them while live).
- No search box, no category filter, no CSV export, no bulk actions.
- No taking down a **draft** (it was never public — refused like withdraw's L-12).
- No change to Search, alerts, reminders or Catalog's guards beyond tests proving `TakenDown` is handled.

## Acceptance criteria (the Definition of Done checklist)

Admin pages (both contexts):

- [ ] AC-1: Every new route is under `/admin` and carries `#[IsGranted('ROLE_ADMIN')]`; anonymous → the
  login redirect, a signed-in non-admin → 403, for each of the 8 routes. Removing **both** locks makes
  the test fail; removing one does not need to (ADR-0005's two locks; Editorial mutation (w)).
- [ ] AC-2: `GET /admin/places` lists places of **every** status (incl. `taken_down` and drafts), 20 per page,
  ordered `id DESC` (UUIDv7 = newest first), with name, kind label, status label, `published_at`, owner id.
  **Exactly 1 SQL statement** (`COUNT(*) OVER ()` for the total), excluding Symfony's user refresh.
- [ ] AC-3: Filters `kind`, `status`, `owner` on places and `status`, `seller` on listings combine with AND.
  A malformed value of any of them (`kind[]=x`, `status=nope`, `owner=not-a-uuid`, `page=-1`, `page=x`,
  `page[]=1`) is **dropped** (page renders 200 without it), never a 400/500. `page` is 1…10 000, else 1.
- [ ] AC-4: The menu shows **Directory → All places, Studio, Rehearsal space, Shop** (from `ProviderKind::cases()`)
  and **Listings → All listings**; exactly one item carries `aria-current="page"` on each admin page,
  including `?kind=studio` vs no kind.
- [ ] AC-5: `GET /admin/listings` — every status, 20 per page, `id DESC`, title, price, status label,
  **Expired** shown iff `status = published AND (expires_at >= :now) IS NOT TRUE` with `:now` from the
  `Clock`, `published_at`, `expires_at`, seller id. **Exactly 1 statement.**
- [ ] AC-6: `GET /admin/places/{id}` is **1 statement**; `GET /admin/listings/{id}` is **≤ 2** (the row +
  Catalog's outline for the category path). Unknown or malformed id → 404. Neither page loads an aggregate.
- [ ] AC-7: The "View public page" link appears iff the place is `published` / the listing is **live**
  (published and `expires_at >= now`).

Take down / reinstate:

- [ ] AC-8: Taking down a **published** or **withdrawn** place/listing sets status `taken_down` and
  `taken_down_at` = the `Clock`'s now; 303 to the detail page with flash "Taken down."; the public page
  is then the same 404 as an unknown id, and the place leaves `/places` / the listing leaves `/browse`.
- [ ] AC-9: Taking down a **draft** → nothing written, flash error "Only a place/listing that was
  published can be taken down.", 303. Taking down a taken-down one → no-op success (same flash,
  `taken_down_at` unchanged — a double-submit).
- [ ] AC-10: Reinstating a taken-down place/listing → status `withdrawn`, `taken_down_at` **kept**; flash
  "Reinstated. The owner can publish it again."; it stays non-public. Reinstating anything else is a
  no-op success. Nothing a moderator does makes anything public (no route, no button, no method).
- [ ] AC-11: CSRF is checked **before** the lookup: a bad token is the same 403 for a known, an unknown
  and a malformed id; tokens are per id (`take-down-place-<id>`, `reinstate-listing-<id>`, …). GET on
  either action route → 405.
  *Amended 2026-12-21 at `/verify` (the code won, on purpose — technical plan, "an admin route-level
  404 is fine"):* the action routes carry `requirements: Requirement::UUID`, so a **malformed** id is
  the router's 404 before CSRF runs. It reveals nothing (no lookup happens); known and unknown
  well-formed ids are the same 403.
- [ ] AC-12: The admin place page shows a contact handle **only if its `*_shown` tick is set** (what is
  or was public) — an unticked handle never appears in the admin HTML. No admin page shows a seller
  profile handle or any email.
- [ ] AC-13 (Directory concurrency): a take-down whose load was overtaken by another save
  (`OptimisticLockException`, D-13) → 303 + flash "This place was changed at the same moment. Check it
  and try again.", nothing written, **no 500 and no Sentry event**.
- [ ] AC-14 (Listing concurrency): the take-down/reinstate write is a **compare-and-set** on
  `(id, status = <loaded status>)` writing only `status` and `taken_down_at`. (a) A seller's revise
  committed between the admin's load and write is **not reverted** (title, description and attribute
  values as the seller saved them); (b) a status changed in between → nothing written, flash "This
  listing was changed at the same moment. Check it and try again.", 303.
- [ ] AC-15: The listing take-down and reinstate run inside `Categories::holdSteady()`
  (`CategoryTreeLockTest` recording double, ADR-0019 d.5).

The owner's side:

- [ ] AC-16: An owner **cannot publish** a taken-down place or listing: `/my-places/{id}/edit` "Save and
  publish" and `/sell/drafts/{id}` "Save and publish" are **not rendered** for it, and a forged POST is a
  422 with root error "A moderator took this place/listing down. It cannot be published." and **nothing
  written** (the revise in the same request is not saved either).
  *Amended 2026-12-21 at implementation (the code won, on purpose):* for **places** "Save and publish"
  is a form button, so when it is not rendered a forged `publish` field is an extra field the form
  ignores — the POST is a plain save, status stays `taken_down` (exactly how a published place
  already treats it). The Domain refusal (D-24) is the backstop for any other caller. The **listing**
  edit reads `action=publish` from the raw body, so there a forged POST is the 422 described above.
- [ ] AC-17: An owner's withdraw of a taken-down place/listing is a **no-op** — the status stays
  `taken_down` (a forged POST must not launder it into `withdrawn`). Renew is refused (already: not published).
- [ ] AC-18: An owner may still **edit** a taken-down place/listing (fields, rooms, Details); every edit
  leaves the status `taken_down`.
- [ ] AC-19: "Your places" and "Your listings" show the status as **"Taken down by a moderator"** (never
  the raw `taken_down`/`Taken_down`) and render no publish/withdraw/renew control for it.
- [ ] AC-20: `TakenDown` is non-public everywhere a status is read: public pages (one 404), `/places`,
  `/browse`, alert matching (`hit()`), renewal-reminder selection, the contact/enquiry form. Catalog's
  guards (C-23…C-26) **count** taken-down listings (`StatusBlindGuardsTest` gains the case).

Quality:

- [ ] AC-21: Every new admin template extends `admin/layout.html.twig` (`AdminLayoutTest` scans the two
  new dirs) and `admin.css` has an `@source` line for each; query values read with `query.all()`, never
  `query.get()` (`?kind[]=x` on every new page is a 200).
- [ ] AC-22: Isolation unchanged: `ListingIsolationTest`, `DirectoryIsolationTest` pass without new
  admissions; the public reads still never select `owner_id`/`seller_id` (existing tests green); the
  `owner_id`/`seller_id` selects live only in the new `forAdmin*` methods.
- [ ] AC-23: Domain unit tests cover L-36…L-38 and D-23…D-25 on both sides of every rule; migration
  `taken_down_at` on both tables, `make migration.make` diffs nothing afterwards.
- [ ] AC-24: **Mutations** — each of the following, applied alone, makes at least one test fail:
  - (a) `takeDown()` accepts a draft (Listing); (b) the same in Directory;
  - (c) `takeDown()` on a taken-down one re-stamps `takenDownAt`;
  - (d) `Listing::publish()` does not refuse `TakenDown`; (e) `ServiceProvider::publish()` does not;
  - (f) `Listing::withdraw()` turns `TakenDown` into `Withdrawn`; (g) the same in Directory;
  - (h) `reinstate()` goes to `Published`; (i) `reinstate()` clears `takenDownAt`;
  - (j) the listing handler uses `save()` instead of the claim (AC-14a);
  - (k) the claim drops `AND status = :from` (AC-14b);
  - (l) the listing take-down outside `holdSteady()`;
  - (m) the place controller does not catch `OptimisticLockException`;
  - (n) CSRF checked after the lookup;
  - (o) both admin locks removed;
  - (p) `query.get('kind')` in the layout or a controller;
  - (q) the admin list issues a second statement (e.g. a per-row category or count lookup);
  - (r) an unticked phone rendered on the admin place page;
  - (s) "Save and publish" rendered for a taken-down listing;
  - (t) a `status <> 'taken_down'` filter in `ListingCategoryUsage`.

## Failure contract

| Condition | Expected behaviour |
|---|---|
| Not signed in / not admin | login redirect / 403 (both locks) |
| Bad or missing CSRF token on take-down/reinstate | 403, before any lookup, same for every id |
| Unknown or malformed id (GET or POST) | 404 |
| Take down a draft | 303 + flash error, nothing written |
| Take down a taken-down / reinstate a non-taken-down | 303 + success flash, nothing written (no-op) |
| Directory: overtaken by another save (`OptimisticLockException`) | 303 + flash "changed at the same moment", nothing written, not logged |
| Listing: claim finds the status changed | 303 + same flash, nothing written |
| Owner publishes a taken-down item (forged POST) | 422, root error, nothing written |
| Owner withdraws a taken-down item | 303 success as today, status unchanged |
| Malformed list filter / page | dropped, 200 |

## Why three slices (owner scope addition, 2026-12-21)

"Users with full CRUD, delete removes everything they own" touches **every context** and three accepted
ADRs (ADR-0005's "no web UI for roles", ADR-0009/0012's erasure specification). Bundling it here would
put a cross-context delete — the riskiest write the repo has — behind the same `/verify` as two list
pages. Split:

1. **admin-moderation** (this) — places + listings, take down / reinstate. ADR-0042.
2. **admin-users** — browse / search / view / create / edit accounts; links owner ids here to accounts.
   ADR-0043 (amends ADR-0005).
3. **identity-erasure** — the "Delete" on the account page: Identity + every context deletes what the
   person owns, in a benign order, completeness proven by a schema scan. ADR-0044.

The owner's "full CRUD" is complete after slice 3; slices 1–2 are each useful alone.
