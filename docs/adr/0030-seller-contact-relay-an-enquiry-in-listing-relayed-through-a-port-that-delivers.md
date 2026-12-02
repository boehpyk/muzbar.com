# ADR-0030: Seller contact relay — an `Enquiry` in `Listing`, relayed through a port that delivers

- **Status:** Accepted
- **Date:** 2026-12-01
- **Established by** the `seller-contact-relay` slice ([spec](../specs/archive/seller-contact-relay/feature-spec.md)
  Q1–Q11; [plan](../specs/archive/seller-contact-relay/technical-plan.md) D1–D16; owner accepted the
  recommendations incl. the anti-spam additions, 2026-12-01) — Phase 2 item 10.
- **Amends** ADR-0009, ADR-0010, ADR-0015 and ADR-0019 — see the dated 2026-12-01 amendments at the
  foot of each. ADR-0021 d.10 and ADR-0029 are **unchanged**: the public read is not touched.

## Context

PRD §6 and §7 promise that public listings expose no email address and that members reach each
other "via proxy mail relays"; Constitution §8 makes email isolation a hard rule. ADR-0029 gave the
seller opt-in phone and Telegram handles; a buyer who wants to *write* still has no way to. The
roadmap's requirement is precise: **neither side sees the other's address until the seller
replies.** Forces:

- **muzbar receives no mail.** There is no MX, no inbound parser, and the box budget (Constitution
  §5) argues against adding one for a first contact feature.
- **The address is Identity's data; the conversation is Listing's.** ADR-0019 d.4 puts an adapter
  with the data's owner. Which way does the port point, and what crosses it?
- **The message text is private, and nothing needs it after the mail is queued.**
- **A relay is a spam channel** for whoever can sign in. Abuse controls must hold without a
  moderation team.

## Decision

1. **A persisted `Enquiry` aggregate, answered once through muzbar (option B, D1).** The buyer's
   message is relayed to the seller with **no `Reply-To`**; the seller answers on
   `/enquiries/{id}`, and that answer is relayed to the buyer with **`Reply-To:` the seller** — the
   seller's address is revealed by the seller's own action, under a sentence that says so. After the
   answer it is ordinary email. **One round only** is the recorded ceiling; inbound relay (option C)
   is the upgrade path and needs its own ADR.
2. **The message text is never stored, logged, or put in an event (D2, D5, D12).** `listing_enquiry`
   holds four ids and three timestamps. The text goes command → `Relay` → mail body. Not storing is
   the privacy feature: nothing to erase, dump, or show on a future admin page. The residual is the
   queue (ADR-0010 amendment).
3. **`Listing::enquire()` is the factory (D3).** L-21 (published) and L-22 (not your own) are rules
   about the listing, so the listing decides them and hands back a separate aggregate holding its
   **id** — the `Attribute::newOption()` shape (ADR-0017). L-22 compares `BuyerId` and `SellerId`
   **by value** (`toString()`): two roles of one person are two types, and `UuidIdShape::equals()`
   across types is a `TypeError` by design.
4. **The Identity crossing is a port that *delivers*, never one that returns addresses (D4).**
   `Domain/Listing/Port/Relay` has `forwardEnquiry()` and `forwardAnswer()`; its adapter
   `Infrastructure/Identity/Integration/RelayForListing` resolves both ids to addresses and builds
   the mail. Addresses exist in one class, for one call. **L-25** — who may be told what, and which
   header carries which address — is stated in the Domain and kept by the adapter, because headers
   are where it lives.
5. **No domain event (D5).** The mail *is* the use case the member asked for, not a consequence of a
   state change, so the handler calls the port (the `TwigPasswordResetMailer` shape). An event's one
   useful payload would be the text, which must never be in one.
6. **Two writes, two orders, opposite answers (D6, ADR-0009).** Sending **saves, then relays** — the
   crash leftover is an inert row no mail points at. Answering **relays, then saves** — the leftover
   is a duplicate answer (benign), never a lost one with `answered_at` set (L-24 would then refuse
   every retry). Each call site names the other. `ponytail:` upgrade to a conditional `UPDATE … WHERE
   answered_at IS NULL` in one transaction with the enqueue if duplicates are ever reported.
7. **Three limiters keyed by ids, never IP, consumed only for a request that would send (D7, D13):**
   `seller_contact_sender` 10/h, `seller_contact_sender_daily` 20/24 h, `seller_contact_listing`
   20/24 h, sliding, default pool. Order: published check → valid form (CSRF + text) → hourly → daily
   → listing. No answer limiter: L-24 caps answers at one per enquiry.
8. **No links in a first message (L-26, D14) — one text type, two doors.** `MessageText::fromString()`
   is the answer's door; `MessageText::firstMessage()` adds L-26 and is the enquiry's. A named
   constructor, because the rule belongs to the *situation*, not to a second kind of text (and a
   boolean flag is unreadable at a call site). A link is a scheme, `www.`, or a domain token whose
   last label is on `LINK_TLDS`, matched on a **probe** (format characters removed, ideographic dots
   folded, lower-cased) that is used for checking only — the returned text is the input byte-for-byte.
   **Ceiling:** spelled-out, spaced, homoglyph and unlisted-TLD addresses pass; English-word TLDs
   (`to no it us by so at is`) are left off on purpose. Not an arms race — the report button is the
   backstop. **The answer is exempt:** spam flows buyer → seller, the seller's answer reveals their
   address by design anyway, and a link to their shop is the most useful thing it can hold.
9. **A report is a fact, not a verdict (D15, D16).** `Enquiry::report()` — L-27 only the seller, L-28
   at most once, a repeat is a no-op, independent of answering. No event, no mail, no threshold, no
   automatic block: an automatic consequence would hand every seller a button that silences a buyer
   site-wide. The owner reads `muzbar:listing:spam-reports` (ids only, read-only) and decides by
   hand. Suspension is a future **Identity** slice.
10. **No tree lock (D10).** Sending reads a `Listing` and writes an `Enquiry`; ADR-0019 d.5 (as
    amended 2026-11-28) binds writes of a `Listing` only.

## Alternatives

- **A. Fire-and-forget mail with `Reply-To:` the buyer.** Half the code, no table — but the seller
  sees the buyer's address on receipt, before anyone replied. Contradicts the requirement.
- **C. Inbound relay (`reply+<token>@muzbar.com`).** Fully masked and multi-round, at the price of
  MX, a parser, bounce handling and a mail-borne attack surface. The upgrade path, not the start.
- **A port that returns addresses** (`Mailboxes::addressOf(SellerId): string`). Carries PII through
  Listing's Application layer — one `logger->info($command)` from a leak — and leaves L-25 to a
  handler that should not know what a header is.
- **An `EnquirySent` event with a mail listener.** No other consumer; the payload the listener needs
  is the text.
- **Store the text** for a seller-side quote or moderation. Nothing reads it; storing creates
  erasure, dump and admin-page exposure.
- **IP-keyed limiters.** The sender is signed in, so the account is the honest subject; a shared IP
  (CGNAT, an office) would lock out strangers.
- **Any-letters TLD rule.** Refuses every `great.Thanks` typo. The list misses `.guitars` — accepted.
- **Automatic block after N reports.** A weapon for competing sellers. Rejected.

## Consequences

- One new table (`listing_enquiry`, no index beyond the PK, no FK), two pages, three routes, one
  owner command, two mails. On the erasure list for **both** parties (ADR-0009 amendment).
- A seller replying to the *enquiry mail* reaches nobody (it goes to `MAILER_FROM`); the mail's first
  line says so.
- **The text rides the queue.** It sits serialized in `messenger_messages` until delivered and in
  `failed` indefinitely after exhausted retries (ADR-0010 amendment). On a request that ends in an
  error, prod's `fingers_crossed` flush can write the `messenger_messages` INSERT (text + addresses)
  to the box's container log — not Sentry. Accepted, same class as the existing email footgun.
- **Watch items:** never "align" `firstMessage()` and `fromString()`; never add `Reply-To` to the
  enquiry mail; never let an address or the text into a log line, event or command output; any new
  relay channel (a second round, a buyer copy) goes through `RelayForListing`.

## Amendment, 2026-12-02 — L-21 means live

Recorded by the `listing-expiry` slice ([ADR-0031](./0031-listing-expiry-a-predicate-on-a-stored-instant-renew-rechecks-like-publish.md), D6).
**Amends decision 3.** L-21 narrows from "published" to **live** (`Listing::isLiveAt($now)`): an
expired listing takes no new enquiry, with the same exception and the same 404. Enquiries sent while
it was live can still be answered and reported — an enquiry outlives expiry as it outlives a
withdrawal.
