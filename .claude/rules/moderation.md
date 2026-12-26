---
paths:
  - "src/src/*/Listing/**"
  - "src/src/*/Directory/**"
  - "src/templates/admin/**"
  - "src/templates/*/admin/**"
  - "src/tests/**/*Moderation*"
  - "src/tests/Functional/Admin/**"
---

# Admin moderation of listings and places

**Moderation** ([ADR-0042](../../docs/adr/0042-moderation-a-roles-act-beside-ownerships-a-taken-down-state-a-moderator-never-makes-anything-public.md)):

- **A moderator never makes anything public.** Reinstate is `TakenDown → Withdrawn`; never add an admin
  publish (it skips the seller's gate, starts a new 30-day life and mails alert subscribers). Mutation (h).
- **A moderated listing is written by `saveModeration()` (a CAS on the loaded status), never `save()`** —
  `save()` would revert a seller's Details edit committed between the admin's load and write (AC-14a).
  Known ceiling (`ponytail:`): a seller's publish/withdraw loaded before the take-down and flushed after
  it overwrites `taken_down` — a `version` on `listing_listing` is the fix.
- **Every owner write path must keep L-37/D-24**: `publish()` refuses `TakenDown`, `withdraw()` is a
  no-op on it. A new door (an API, an import) that sets status directly launders a take-down.
- **Add `taken_down_by` before a second `ROLE_ADMIN` is granted** (ADR-0042 D4).
- **Never `kind` as a controller variable in an admin template** — `admin/layout.html.twig` `set`s its own
  `kind` (the raw query value) in the shared context, which overwrites yours (`placeKind` on `/admin/places`).
- **"Take down" keeps the photo files**: whoever has a photo's URL can still open it. Remove the photo too. Removal works in
  every status, is not recorded and tells nobody (ADR-0047); a moderator can neither add nor reorder (L-41, and D-28 for places).
- **A new table with a `listing_id` belongs in `DoctrineListingRepository::remove()`** — `DeleteListingTest` finds tables
  by that column and fails until the fixture has a row in it. Lock the row **first**, delete the listing **last**.
- **Never drop `lockRow()`'s refusal from `writeValues()`**: an `UPDATE` of a deleted listing is silent, and the values
  inserted after it block C-25/C-26 for good, with nothing in the admin to clear them.
- Admin lists drop bad filters (`query->all()`, `tryFrom`), clamp `page` to 1…10 000, and are one
  statement each; only `forAdmin*`/`DbalAdminListings` select `owner_id`/`seller_id` for display.
