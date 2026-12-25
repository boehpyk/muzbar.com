# Feature Spec: listing-unlisted-brand

> The *what & why*. Must not contradict the [Constitution](../../constitution.md) or an accepted ADR.

- **Feature:** `listing-unlisted-brand`: a seller whose brand is not in the list types it and carries on;
  the admin later turns the name into a real brand, maps it to an existing one, or ignores it.
- **Bounded context(s):** **Listing** (keeps the typed name, replaces it) and **Catalog** (gains the
  approved option through its existing handler).
- **Related PRD items:** US-1.
- **Governing ADRs:** [0017](../../adr/0017-attribute-schema-attributes-and-options-as-separate-aggregates.md),
  [0019](../../adr/0019-listing-context-cross-context-ports-leaf-only-under-one-lock-in-two-modes.md),
  [0020](../../adr/0020-attribute-values-parts-of-listing-validated-against-catalog-schema-guarded-by-refusal.md),
  [0027](../../adr/0027-symfony-ux-under-assetmapper-live-component-renders-controller-writes.md),
  [0042](../../adr/0042-moderation-a-roles-act-beside-ownerships-a-taken-down-state-a-moderator-never-makes-anything-public.md).
- **Status:** **Behaviour agreed with the owner 2026-12-23. Deferred** until work on the user-facing UI
  starts (roadmap §*Waiting for the user UI*). The technical plan and task list are written then, against
  the form as it is at that point; run `/plan listing-unlisted-brand`.
- **Date:** 2026-12-23

## Preconditions

- The Brand options are imported, on root category **Instruments**: met on dev and production, 2026-12-25.
- Independent of [`gear-reference`](../gear-reference/feature-spec.md). If that has shipped, AC-11 applies.

## Ubiquitous language

| Term | Means | Not to be confused with |
|---|---|---|
| **Brand option** | A brand a seller can pick, and a buyer can filter by | a gear brand (Editorial's reference list) |
| **Unlisted brand** | The name a seller typed because no option fitted. It belongs to that listing only | an unapproved Brand option: there is no such thing |
| **Approve** | Create a Brand option from the name and give it to every listing that typed the name | publishing a listing |
| **Map** | Give those listings an option that already exists (`Fendr` → `Fender`) | renaming an option |
| **Ignore** | Stop showing the name to the admin; listings keep it | deleting it |

## User stories

As a **seller**, I want **to enter a brand that is not in the list** so that **I can publish now**.
As the **admin**, I want **to see those names and decide once per name** so that **the list grows without
typos in it**.

## In scope

- **"My brand isn't listed"** as the first entry of the Brand select; choosing it shows a text field.
- An admin page of typed names with listing counts, and the three actions.

## Non-goals

- **No option is created when a seller saves.** Typos and jokes must not reach other sellers' forms or
  the Brand filter, and a seller's save must not take Catalog's exclusive lock.
- No approval before publishing: the listing is public at once, with the name as typed.
- No unlisted *model* (Model is already free text), and no other attribute gets this.
- No mail to the seller, no event, no automatic approval, no fuzzy suggestions.
- The typed name is not a filter, and not in text search (which covers title and description only).

## Rules

| # | Rule |
|---|---|
| **U-1** | A listing has a Brand option **or** an unlisted brand, never both. |
| **U-2** | An unlisted brand is one line of 1–100 characters (an option label's limit), no control characters, valid UTF-8. |
| **U-3** | A typed name equal to an active option, ignoring case and outer spaces (`AttributeLabel::key()`), **is** that option. |
| **U-4** | Approve and map change only listings that **still** hold that typed name at the moment of the write. |
| **U-5** | Approve and map change nothing else: status, `published_at`, `expires_at` and every other value stay. |

## Acceptance criteria

- [ ] **AC-1 (form)** — with a Brand attribute in the schema, the select's first real entry is *"My brand isn't
      listed"*. Choosing it re-renders the form with a text field in the select's place and a way back to
      the list; every other typed value is kept.
- [ ] **AC-2 (without JS)** — the text field is always visible, labelled *"Brand, if not listed"*, and the form
      saves the same way.
- [ ] **AC-3 (save)** — `Harley Benton` as an unlisted brand saves and publishes. The public page shows
      `Brand: Harley Benton`, escaped. No row is added to `catalog_attribute_option`.
- [ ] **AC-4 (already listed, U-3)** — typing ` fender ` stores the option `Fender` and no typed name. An
      archived option is not selected this way; the name stays typed.
- [ ] **AC-5 (one or the other, U-1)** — an option submitted together with a typed name is a 422 on the field:
      *"Choose a brand or type one, not both."* Choosing the entry and typing nothing saves no brand;
      if Brand is `required`, publishing is then refused as for any blank, and a typed name satisfies it.
- [ ] **AC-6 (edit)** — the edit page reopens with the typed name in the field. Picking an option and saving
      removes the typed name; blank clears it.
- [ ] **AC-7 (admin page)** — one row per name per Brand attribute, grouped by U-3's key, showing the spellings,
      the number of listings of **every** status, and links to them; most used first. A name disappears when
      its last listing is deleted or changed. Admin only (ADR-0005's two locks); no GET writes.
- [ ] **AC-8 (approve)** — with an editable label, creates the option and gives it to all listings in the group.
      They then match the Brand filter. If the option already exists, approve acts as map, not an error.
- [ ] **AC-9 (map)** — picks an existing active option; the group's listings get it and no option is created.
- [ ] **AC-10 (safe, U-4, U-5)** — a seller who picks `Gibson` after the admin opened the page keeps `Gibson`.
      Other values are byte-identical, and no listing changes status. If the option is created but updating
      listings fails, the name is still on the page and repeating the action finishes the job. A seller's
      save that started earlier may put the typed name back: it then reappears on the page.
- [ ] **AC-11 (with gear-reference)** — an unlisted brand is matched to a gear brand by name exactly as an option's
      label is: articles on the listing page, live listings on the article page, and Model suggestions.
- [ ] **AC-12 (ignore)** — the name leaves the page, stays away when another listing types it, and can be shown
      again. Listings are unchanged.
- [ ] **AC-13 (erasure)** — deleting an account removes its typed names with its listings; any table that remembers
      ignored names is classified in `ErasureCompletenessTest`. A seller may type personal data, so an
      ignored name must not survive in readable form unless the plan justifies it.

## Failure contract

| Condition | Expected behaviour |
|---|---|
| Name too long, more than one line, control characters, invalid UTF-8 | 422 on the field, input kept, nothing written |
| Two admins or tabs approve the same name | one option; the second run finds nothing left to change, no 500 |
| Option archived between page load and map | refused with a flash, nothing written |
| Bad CSRF token | 403 |
| No Brand attribute in the category | no entry and no field; the form is as today |

## Notes for the technical plan (verified in the code 2026-12-23)

- **Where the typed name lives.** Leading candidate: a **text attribute** (code `unlisted-brand`) beside
  Brand, so storage, display and erasure already exist. U-1, U-2 and "satisfies `required`" are then rules
  between two attributes, which `Listing` does not have today: `AttributeValue::ofText()` allows 200
  characters, and required is checked per attribute. The alternative is a third kind of choice value.
  Decide it with an ADR.
- **The select entry is form state.** It must never reach `ReviseListing` as an option id. `ChoiceType`
  rejects unknown values, so the entry has to be a real choice that the form layer removes.
- **Two transactions, in this order:** create the option (Catalog, exclusive lock), then change the listings
  (Listing, `holdSteady()`). The reverse order would name an option that does not exist.
- **Changing listings is a system write**, so never `Listing::save()`, which rewrites every value from a loaded
  copy (ADR-0032). A new method on Listing's repository, still the only writer of values, locks the listing
  rows `FOR UPDATE` as `writeValues()` does, and replaces only rows that still hold the typed text.
- **Every current status is included**, `taken_down` too: the change makes nothing public.
- Today only the category select re-renders the form (`ListingForm`); this adds the Brand select, as
  `gear-reference` S2 also does. Whichever ships second reuses it.
