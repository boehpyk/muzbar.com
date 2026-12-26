---
paths:
  - "src/src/Infrastructure/Listing/Form/**"
  - "src/src/Infrastructure/Listing/Http/**"
  - "src/src/Application/Listing/**"
  - "src/templates/listing/**"
  - "src/tests/**/Listing/**"
---

# The seller form and its Live Component

- **The listing form carries no length constraints.** A Symfony `Length` would answer first, with its
  own wording, and override the failure contract; the value objects are the only bound.
  **Exception: a Details choice/boolean is a `ChoiceType`**, which rejects a tampered option itself
  (its `invalid_message` is the contract's wording) before the Domain sees it — so no HTTP test can
  catch a Domain that accepts any UUID; `AttributeRuleTest`/`ListingTest` do.
- **Blank Details fields are omitted from `ReviseListing`, and revise replaces the whole value set —
  so blank = clear.** The edit page also drops stored values whose attribute is no longer on the form,
  or the next save would be refused for an attribute the seller cannot see — the dormant ones survive
  anyway, because `revise()` carries them over itself (L-17).

- **The photo routes answer every refusal with a 303 and a flash, never a 422** (ADR-0047). The listing form has no `action`
  on purpose, so the edit page rendered under `/photos` would make the next "Save changes" post the listing there.

**The listing wizard** ([ADR-0027](../../docs/adr/0027-symfony-ux-under-assetmapper-live-component-renders-controller-writes.md)):

- **The live endpoint writes nothing.** `ListingForm` has no `#[LiveAction]` and injects no handler,
  repository or `Categories` port; `ListingFormIsolationTest` scans for all three (mutation (a)). A
  Live Component that needs to write must justify, **in its own ADR**, why the page's POST cannot.
- **`details_for` is read from the raw body once and validated before anything trusts it.**
  `SellController` reads `$request->request->all()` (never `InputBag::all('listing_form')` — the
  string-vs-array footgun), checks it against the **offered** category choices — invalid is **empty**
  on `/sell` and the **stored category** on edit — and builds the form for it. Details are forwarded
  and "Save and publish" honoured **only when `details_for` = the submitted category**; otherwise
  `/sell` drafts without details (mutations (b), (c), (n), (o)). On **edit**, `details_for` = the
  **stored** category is the JS-free path (forward, L-10 drops on a re-file, no publish); **any other**
  valid value (a failed or in-flight morph) is a 422 root error "The details shown are for another
  category. Reload the page." with nothing written — revise replaces the whole set and blank = clear,
  so forwarding another category's Details silently deleted values (found by `/verify`). The 422
  re-renders the **validated** `details_for` (`SellController::view()`), never the submitted one.
- **`ListingPublished` now also comes from create** (`/sell` "Save and publish", via
  `DraftListingHandler`), dispatched after `holdSteady()` returns. `search-alert-match` (14) and any
  other listener must not assume a publish follows a revise.
- **Invalid UTF-8 in `formValues` 500s the component.** A refused POST (`"ab\xC3"` in the
  description, a 422) re-renders it, and its state is JSON in `data-live-props-value` —
  `json_encode` fails. `#[PostMount(priority: -10)] scrubFormValues()` `mb_scrub`s every string
  after the trait extracts them. The page itself renders the bytes fine (Twig substitutes).
- **`data-loading="addAttribute(aria-busy)"` sets `aria-busy=""`, which ARIA reads as false** — so
  the listing form uses no directive: Live's loading plugin itself sets `aria-busy="true"` on the
  component root during a request, and `_forms.scss` dims `[aria-busy="true"] .listing-form-details`.
- **A network-level morph failure wedges the component until a reload** (ux-live-component 3.8.1,
  hand-check 3a): the root keeps `aria-busy="true"`, the Details stay dimmed, and later category
  changes send no request. Nothing is lost — the page can still be submitted, and **AC-16b's guard
  (`details_for` neither submitted nor stored → 422) is the only thing that stops a wedged page from
  saving the wrong Details** (blank = clear). Never "simplify" that guard away. Recovery handling
  is a known ceiling; re-check after any ux-live-component upgrade.
- **The morph's statement budget (AC-8: `/sell` ≤ 3, edit ≤ 5; one more with a
  Brand chosen beside a Model field, ADR-0045) excludes the one `identity_user`
  SELECT** — Symfony refreshing the signed-in user on every authenticated request, not the
  component. Count it and every budget is off by one; filter it by name, nothing else.
- **No user or someone else's listing on a live request is a 404 — never `AccessDenied`.** The
  firewall's entry point would run and overwrite the stashed target path (the overlay's intended
  action, ADR-0015; mutation (q)). No `access_control` rule for `/_components` either: the
  component's per-render `DbalSellerDrafts::find()` is the guard (mutation (e)).
- **`ListingForm` must be mounted with the controller's form** (`<twig:ListingForm :form="form" …>`):
  the first render is the controller's form, errors and all; only **re**-renders build it in
  `morph()`/`instantiateForm()`, which throws without one.
- **The test-env debug 404 echoes the posted live props** (the request is in the trace), so "no
  listing data in the response" cannot be asserted on the raw body — `ListingFormComponentTest`
  compares the exception `<h1>` of the two 404s and asserts no `data-live-props-value`.
