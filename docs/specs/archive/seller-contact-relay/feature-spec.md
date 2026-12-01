# Feature Spec: seller-contact-relay

> The *what & why*. Disposable: it dies once the feature ships and its behaviour lives in tests +
> code. Make it **executable** (measurable, enumerated), not pretty. Must not contradict the
> [Constitution](../../constitution.md) or an accepted ADR.

- **Feature:** `seller-contact-relay`, Phase 2 item **10 of 15** — the second seller-contact slice
  (item 8, `seller-contact-handles`, was the first)
- **Bounded context(s):** **`Listing`** — a new aggregate, **`Enquiry`**, minted by `Listing`
  (`Listing::enquire()`), and a new port, **`Relay`**, in Listing's words. **`Identity`** owns the
  port's adapter (`Infrastructure/Identity/Integration/RelayForListing`), because the one thing it
  reads — an account's email address — is Identity's data (ADR-0019 d.4). **No `User` change, no
  Identity Domain or Application change. No Search change. No Catalog change.**
- **Related PRD items:** §6 (*"Public listings hide raw user email addresses … exposing only … direct
  mail-relay forms, phone, or Telegram handles"*), §7 Privacy Guardrails (*"public interfaces handle
  communication via proxy mail relays"*), Constitution §8 (email isolation is a hard rule;
  anti-abuse on dispatch).
- **Governing ADRs:** [ADR-0008](../../adr/0008-domain-events-recorded-on-the-aggregate.md) (no event
  this slice — plan D5), [ADR-0009](../../adr/0009-email-verification-tokens-modelled-in-the-domain.md)
  (reference by id, no FK, two writes in a deliberate order — **two more opposite answers**, plan D6;
  erasure list — **amended**), [ADR-0010](../../adr/0010-event-delivery-and-transactional-mail.md)
  (async mail — **amended**: private text now rides the queue), [ADR-0013](../../adr/0013-error-tracking-hosted-sentry-one-capture-path.md)
  (scrubber is the second line), [ADR-0015](../../adr/0015-intended-action-redirect-and-login-overlay.md)
  (overlay trigger, intended action, no GET writes — **amended**: two new protected routes),
  [ADR-0019](../../adr/0019-listing-context-cross-context-ports-leaf-only-under-one-lock-in-two-modes.md)
  (a context's need is its own port; adapter with the data's owner — **amended**: first adapter in
  `Infrastructure/Identity/Integration`), [ADR-0021](../../adr/0021-listing-lifecycle-in-the-aggregate-completeness-on-public-writes-dispatch-after-commit.md)
  d.10 / [ADR-0029](../../adr/0029-seller-contact-handles-a-seller-profile-in-listing-derived-on-the-public-read.md)
  (the public read never selects `seller_id` — **unchanged**), and **ADR-0030** (new, task T0).
- **Status:** Approved 2026-12-01 — Q1–Q11 as recommended (incl. the anti-spam additions: daily
  sender cap, no links in a first message, "Report as spam" + an owner console command)
- **Date:** 2026-12-01

> **What this slice teaches, beyond the feature.**
>
> 1. **A port names a need, not data.** Listing needs "deliver this to the seller" — not "give me
>    the seller's address". A port that *returns* an address puts PII in the Application layer, one
>    log line from a leak; a port that *delivers* keeps both addresses inside one Infrastructure
>    adapter. The Domain decides **who may be told what** (L-25); the adapter only knows **where**.
> 2. **The mail is the use case, not a consequence of it.** `NotifyUserOnPasswordChanged` is a
>    listener because a password change is the fact and the notice is a side effect. Here the user's
>    intent *is* "send this to the seller": the handler calls the port, there is no event, and the
>    message text never enters an event, a listener or a log.
> 3. **The parent is the factory.** `Listing::enquire()` decides L-21/L-22 — rules about the listing,
>    kept by the listing — and hands back a separate aggregate that holds only its id (ADR-0017's
>    `Attribute::newOption()` shape).
> 4. **ADR-0009's save-order rule, twice, opposite answers, in one slice.** Sending saves the
>    enquiry *then* queues the mail (the crash leftover is an inert row); answering queues the mail
>    *then* saves (the crash leftover is a duplicate reply, never a lost one).
> 5. **One text type, two doors.** The same `MessageText` is a buyer's first message *and* a seller's
>    answer, but only the first may not carry a link (L-26): a rule that belongs to the *situation*, so
>    it is a named constructor (`MessageText::firstMessage()`), not a second type and not a flag.
> 6. **A report is a fact, not a verdict.** `Enquiry::report()` records that the seller called it spam
>    and nothing else happens: no automatic block, no mail. The owner reads the facts
>    (`muzbar:listing:spam-reports`) and decides. Suspension is a future Identity slice.
> 7. **Not storing is a privacy feature.** The message text has no column: nothing to erase, nothing
>    to leak from a dump, nothing for a future admin page to show.

## Ubiquitous language (this slice)

| Term | Means | Not to be confused with |
|---|---|---|
| **Enquiry** | A signed-in member's first message to the seller of a **published** listing, relayed by muzbar. An aggregate: ids + when it was sent + when (if) it was answered. **Holds no text and no address.** | a "message thread" or "conversation" (muzbar relays one round only); a "contact channel" (phone/Telegram, ADR-0029) |
| **Buyer** | The member who sent an enquiry. Listing's word for that user, as `BuyerId` (a local id, like `SellerId`). | a "user" (Identity's word); anyone who *buys* — no sale happens on muzbar |
| **Seller** | The member who owns the listing (existing, ADR-0019 d.2). | — |
| **Answer** | The seller's one reply to an enquiry, written on muzbar and relayed to the buyer **with the seller's address as `Reply-To`**. At most one per enquiry (L-24). | the buyer's later email reply — that goes mailbox-to-mailbox, muzbar is not in it |
| **Relay** | muzbar forwarding an enquiry or an answer by email so that **neither side sees the other's address until the seller answers** (L-25). The Domain port of that name. | an inbound mail relay (muzbar receives no mail — non-goal) |
| **Message text** | The free text of an enquiry or an answer: 1–2000 characters, line breaks and tabs allowed, no other control character, valid UTF-8. VO `MessageText`. **Never stored.** | `ListingDescription` (stored, 0–5000) |
| **First message** | The text of an enquiry, the buyer's opening message. It may not contain a **link** (L-26). An answer is not a first message. | the answer (links allowed) |
| **Link** | Anything in a first message that looks like a web address: a scheme (`http://`, `https://`, any `xyz://`), `www.`, or a `name.tld` token whose last label is on a fixed list of common TLDs (`example.com`, `t.me/x`, `bob@gmail.com`). The precise rule is plan D14. | a phone number, a Telegram `@handle`, "e.g.", "3.5mm" (none is a link) |
| **Spam report** | The seller's record that an enquiry was spam: `reported_at` on the `Enquiry`, set once (L-27, L-28). Triggers nothing. | a block or suspension (future Identity slice); a moderation queue |

### Who sees what (the relay's whole privacy contract — L-25)

| Moment | Seller (Ann) sees | Buyer (Bob) sees |
|---|---|---|
| Bob opens the contact form | — | Ann's listing (public page). **No address.** |
| Bob sends; Ann gets the **enquiry mail** | Bob's text, the listing, a "Reply on muzbar" link. `From:` muzbar. **No `Reply-To`. No address, name or id of Bob.** | — |
| Ann does nothing | Never learns Bob's address. | Never learns Ann's address. |
| Ann answers on muzbar; Bob gets the **answer mail** | — (her page says what will happen, below) | Ann's text, the listing. `From:` muzbar, **`Reply-To:` Ann's address.** This is the moment Ann's address is revealed — by her choice, stated on the form. |
| Bob replies from his mailbox | Bob's address (his own mail client sends it). Revealed by **his** choice, stated in the answer mail. | — |
| Ann replies in her mail client to the *enquiry* mail | The reply goes to muzbar's `From:` address and is lost (no inbound mail — the mail says so in its first line). | — |

## User story

As a **signed-in member looking at gear**, I want **to send the seller a message from the listing
page** so that **I can ask about the instrument without either of us publishing an email address**.

As a **seller**, I want **to read a buyer's question in my inbox and answer it once on muzbar** so that
**the conversation can continue by plain email if — and only if — I choose to answer**.

## In scope

- **The public listing page** (`/listings/{id}`) gains `aside.listing-relay` **after**
  `article.listing` (outside it, so `PublicListingTest`'s anonymous-vs-signed-in `article.listing`
  comparison is untouched): one link, **"Message the seller"** — signed in → `/listings/{id}/contact`;
  anonymous → the ADR-0015 overlay trigger
  `/login?_target_path=/listings/{id}/contact` with `data-auth-overlay` (the layout's `is_granted`
  branch, copied).
- **`GET /listings/{id}/contact`** (`ROLE_USER`): heading *"Message the seller"*, the listing title
  linked back, a textarea **"Your message"**, a **Send** button, and the privacy line *"The seller
  gets your message by email. They do not see your email address; if they answer, you get their
  reply by email and can continue from there."* Same 404 as the public page for draft, withdrawn,
  unknown and malformed ids. Writes nothing.
- **`POST /listings/{id}/contact`**: CSRF → published check (404) → form → **two rate limiters**
  (per sender, per listing) → `SendEnquiry`. Success → 303 to `/listings/{id}` with flash *"Your
  message was sent to the seller."* One `listing_enquiry` row; one queued mail to the seller.
- **`GET /enquiries/{id}`** (`ROLE_USER`, the enquiry's seller only — anyone else is the one 404):
  *"A buyer asked about \"{title}\""*, the sent date, and either the answer form (textarea **"Your
  answer"**, **Send answer**, and *"The buyer will get your answer by email with your email address as
  the reply address, so they can answer you directly."*) or, once answered, *"You answered on {date}."*
  and no form. Writes nothing. This is the link in the enquiry mail.
- **`POST /enquiries/{id}`**: CSRF → form → `AnswerEnquiry`. Success → 303 to `/enquiries/{id}` with
  flash *"Your answer was sent. The buyer can now reply to you by email."* One queued mail to the
  buyer with `Reply-To` = the seller.
- **Two mails** (text + HTML each, under `templates/email/`): the **enquiry mail** to the seller and
  the **answer mail** to the buyer, exactly as the *who sees what* table says.
- **`MessageText`** free-text VO, with **no links in a first message** (L-26; *"Links aren't allowed in
  a first message."*); **`Enquiry`** aggregate (L-21…L-24, L-27, L-28); the **`Relay`** port (L-25);
  **three limiters** in `rate_limiter.yaml` (`seller_contact_sender` 10/hour,
  `seller_contact_sender_daily` 20/24 h, `seller_contact_listing` 20/24 h — Q3), keyed by **ids,
  never IP**; **both** sender limiters must pass.
- **"Report as spam"** on `/enquiries/{id}`: a button posting to **`POST /enquiries/{id}/report`**
  (CSRF, seller-only, idempotent) → 303 back with flash *"Thanks — your report was recorded."*; the
  page then shows *"You reported this message as spam on {date}."* instead of the button. Answering
  stays possible either way. Nothing automatic happens.
- **`muzbar:listing:spam-reports`** (owner console, read-only): one row per buyer with at least one
  reported enquiry — `buyer_id`, reported count, enquiries sent, last report time — most-reported
  first; ids only. The owner maps an id to an account with SQL and decides by hand.

## Non-goals (explicit, hold the line)

- **No inbound mail.** muzbar receives nothing; no `reply+<token>@muzbar.com`, no MX, no webhook
  parser. A seller replying to the enquiry *mail* reaches nobody — the mail says so.
- **No threads, inbox or message history** on muzbar. One enquiry, at most one answer; after that it is
  ordinary email between two people. No "my enquiries" list for buyers or sellers.
- **No stored message text** (Q2). Not the enquiry's, not the answer's.
- **No buyer copy** of their own enquiry (Q4), no read receipts, no "seller has seen it".
- **No names.** Neither mail names either party (muzbar has no display names); the buyer is "a muzbar
  member".
- **No domain event** (plan D5). No search-alert, no notification preference, no unsubscribe link
  (a relayed person-to-person mail is not a bulk mail).
- **No link stripping, spam scoring or content moderation** of message text. A rate limit and a
  signed-in sender are this slice's abuse controls; a "report" button is a later slice if abuse appears.
- **No anonymous senders** and no CAPTCHA (signed-in = verified, `VerifiedAccountUserChecker`).
- **No suspension, block or automatic consequence of a report** — no threshold, no hiding, no mail to
  the buyer. Suspending a member is a future **Identity** slice that may read these facts.
- **No link arms race.** L-26 catches the ordinary forms and the cheap Unicode tricks (full-width dots,
  zero-width characters); spelled-out (`example dot com`), spaced, homoglyph and unlisted-TLD
  addresses pass — the recorded ceiling (plan D14). The report button is the backstop.
- **No pruning or retention job** for `listing_enquiry` (Q6) — on the erasure list instead.
- **No change** to the public read's statement (`findPublished()`), the handles, `/browse`, or any
  Catalog guard.

## Acceptance criteria (the Definition of Done checklist)

Fixture: **Ann** (verified, `ann@example.test`) sells published listing **P** ("Fender Precision V"),
draft **D**, withdrawn **W**. **Bob** (verified, `bob@example.test`) and **Carol** (verified) have no
listings. Every functional test uses `ClearsRateLimiters`; mail is asserted under the `sync`
transport (`MailerAssertionsTrait`).

### Value object — `MessageText` (Domain unit, no kernel)

- [ ] **AC-1 (accepted)** — `MessageText::fromString()` accepts and keeps: `"Is it still available?"`;
      a text with inner `\n`, `\r\n` and `\t`; exactly **2000** characters, including a 2000 × `é`
      (4000-byte) text; surrounding `" \t\n\r"` trimmed, inner whitespace kept byte-for-byte.
- [ ] **AC-2 (refused)** — `InvalidMessageText` for: `''`; `" \n\t\r "` (blank after trim); 2001
      characters; `"Hi\0there"`; **`"Hi\0"`** (a trailing NUL — PHP's default `trim()` list would
      launder it); `"Hi\x0B"` (vertical tab); `"Hi\x7F"`; `"\x1B[31mred"`; `"Hi\u{0085}"` (NEL, a
      C1 control); `"ab\xC3"` (invalid UTF-8). The exception message is a fixed sentence (the
      too-long one carries the character count only) and **contains no part of the input**.
      *Amended 2026-12-01 (the test won, on purpose):* the too-long sentence carries the **limit**
      (2000, the failure contract's wording), never the input's length — the test asserts the
      input's length does not appear.

### Aggregate (Domain unit)

- [ ] **AC-3 (enquire)** — `$p->enquire($enquiryId, $bob, $now)` on a published listing returns an
      `Enquiry` whose `listingId()` = P's, `sellerId()` = P's seller, `buyerId()` = Bob, `sentAt()` =
      `$now`, `answeredAt()` = null. The listing's state is unchanged and it records no event.
- [ ] **AC-4 (L-21, L-22)** — on a draft and on a withdrawn listing `enquire()` throws
      `ListingNotPublished` (L-21); with the buyer's id equal (by value) to the seller's it throws
      `CannotEnquireAboutOwnListing` (L-22); on the seller's **own draft** L-21 is thrown (L-21 is
      checked first, so a seller's own non-public listing looks like any other non-public listing).
- [ ] **AC-5 (L-23, L-24)** — `answer($ann, $t)` sets `answeredAt()` = `$t`;
      `answer($bob, …)` throws `NotTheSeller` and leaves `answeredAt()` null; a second
      `answer($ann, $t2)` throws `EnquiryAlreadyAnswered` and `answeredAt()` stays `$t`.

### Sending an enquiry (Feature, DAMA)

- [ ] **AC-6 (send)** — Bob, signed in, `POST /listings/P/contact` with a valid token and
      `"Is it still available?"` → **303** `/listings/P`, flash *"Your message was sent to the
      seller."* Exactly one `listing_enquiry` row: `listing_id` = P, `seller_id` = Ann, `buyer_id` =
      Bob, `sent_at` set, `answered_at` NULL. Exactly **one** mail: `To:` exactly
      `ann@example.test`; `From:` `MAILER_FROM`; **no `Reply-To`, `Cc` or `Bcc` header**; subject
      `A muzbar member asked about “Fender Precision V”`; text and HTML parts contain the message and
      the absolute URL of `/enquiries/{id}`; **no header or part contains `bob@example.test` or Bob's
      user id**.
- [ ] **AC-7 (GET writes nothing)** — `GET /listings/P/contact` as Bob → 200 with the textarea and a
      CSRF field; `listing_enquiry` row count and the mail count are unchanged; no statement of the
      request is an `INSERT`/`UPDATE`/`DELETE` (`QueryRecordingStatement`).
- [ ] **AC-8 (one 404)** — for D, W, an unknown UUID and `not-a-uuid`: `GET` and `POST
      /listings/{id}/contact` as Bob → **404**, the body identical (after `ReadsListingPages::
      normalised()`) to `GET /listings/{id}`'s 404 for the same id; no row, no mail, and **no
      limiter token consumed** (both limiters' remaining tokens for Bob/the id unchanged).
- [ ] **AC-9 (own listing, L-22)** — Ann `POST /listings/P/contact` → **422**, the form re-rendered
      with her text and the root error *"This is your own listing."*; no row, no mail.
- [ ] **AC-10 (text refused)** — blank, 2001 characters, an inner NUL, and invalid UTF-8 each → **422**,
      the error on the textarea (failure contract), the submitted text re-rendered (scrubbed of
      invalid bytes); no row, no mail, no limiter token consumed.
- [ ] **AC-11 (CSRF)** — missing or wrong `_token` → 422 with the form's CSRF error; no row, no mail,
      no token consumed.
- [ ] **AC-12 (anonymous → overlay → intended action)** — anonymous `GET /listings/P` →
      `aside.listing-relay a[data-auth-overlay]` with `href` = `/login?_target_path=%2Flistings%2F<P>%2Fcontact`;
      as Bob → a plain `a[href="/listings/<P>/contact"]` without `data-auth-overlay`.
      *Amended 2026-12-01:* Symfony leaves `/` unencoded in a query string, so the test parses the
      href and asserts `_target_path` = `/listings/<P>/contact` rather than the `%2F` spelling. The existing
      anonymous-vs-Bob `article.listing` equality test is **unchanged and green**. Anonymous `GET`
      and `POST /listings/P/contact` → redirect to `/login` (entry point), nothing written; after
      signing in from `/login?_target_path=/listings/P/contact`, Bob lands on the contact form
      (`IntendedActionRedirectTest` gains this case).
- [ ] **AC-13 (rate limits, keyed by id)** — with Bob's `seller_contact_sender` bucket exhausted
      (through `limiter.seller_contact_sender`, `BrowseRateLimitTest`'s pattern) → Bob's POST is
      **429**, the form re-rendered with *"You have sent a lot of messages in the last hour. Please try
      again later."*, no row, no mail — and **Carol's POST from the same client IP succeeds** (the key
      is the user, not the IP). With P's `seller_contact_listing` bucket exhausted → any sender's POST
      to P is 429 with *"This listing has received a lot of messages today. Please try again
      later."*; a POST to another of Ann's published listings succeeds. Config: sender 10 per 1 hour,
      listing 20 per 24 hours, both `sliding_window`, both on the default `cache.rate_limiter` pool.
- [ ] **AC-14 (no header injection)** — text `"Hi\r\nBcc: eve@example.test\r\nSubject: x"` → 303; the
      one mail's recipients are exactly `[ann@example.test]`, it has no `Bcc` header, its subject is
      unchanged, and the text appears in the body.
- [ ] **AC-15 (HTML escaped)** — text `<script>alert(1)</script><a href="https://evil.example">x</a>`
      → the HTML part contains `&lt;script&gt;` and no `<script` and no `href="https://evil.example"`.
      Line breaks render as `<br>` (`nl2br` after escaping).
      *Amended 2026-12-01:* this text contains a link, so as a **first message** it is a 422 (L-26).
      The enquiry mail is tested with link-free markup; the literal text above runs on the **answer**
      mail, where links are allowed.

### Answering (Feature, DAMA)

- [ ] **AC-16 (seller's page)** — after AC-6, `GET /enquiries/E` as Ann → 200 with P's title, the
      sent date and the answer form; writes nothing (AC-7's recorder check). As Bob (the buyer!),
      as Carol, for an unknown UUID and for `not-a-uuid` → **404, identical bodies** (normalised).
      Anonymous → redirect to `/login` with the target stashed; after sign-in Ann lands on
      `/enquiries/E`.
- [ ] **AC-17 (answer)** — Ann `POST /enquiries/E` with `"Yes, still here."` → **303** `/enquiries/E`,
      flash *"Your answer was sent. The buyer can now reply to you by email."*; `answered_at` set.
      Exactly one mail: `To:` exactly `bob@example.test`; **`Reply-To:` exactly `ann@example.test`**;
      `From:` `MAILER_FROM`; no `Cc`/`Bcc`; subject `The seller of “Fender Precision V” answered`;
      both parts contain the answer and the sentence *"Reply to this email to answer the seller — your
      reply will show them your email address."*
- [ ] **AC-18 (L-24 at the door)** — a second `POST /enquiries/E` → **409**, the page shows
      *"You answered on {date}."* and no form; no mail; `answered_at` unchanged. `GET` after the answer
      shows the same, without a form.
- [ ] **AC-19 (L-23 at the door)** — Bob and Carol `POST /enquiries/E` with valid tokens (minted
      through the CSRF token manager, `mintToken()`) → the AC-16 404; no mail; `answered_at` NULL. A
      posted `seller_id`/`sellerId` field is ignored — the seller id comes **only** from the session.
- [ ] **AC-20 (answer after withdrawal)** — Bob enquires about P, Ann withdraws P, Ann answers → 303,
      mail sent (the enquiry outlives the listing's public life — Q5).
- [ ] **AC-21 (answer refused, and the order)** — blank / 2001 chars / NUL / invalid UTF-8 / bad
      CSRF → 422 as AC-10/AC-11; nothing written, no mail. **With the `Relay` adapter swapped for one
      that throws** (concrete service id + `disableReboot()`, CLAUDE.md), Ann's answer → 500 and
      **`answered_at` stays NULL**, so a retry after the adapter is restored succeeds (plan D6: queue
      first, then save).

### Anti-spam (owner addition, 2026-12-01)

- [ ] **AC-22 (daily sender cap)** — with Bob's `seller_contact_sender_daily` bucket exhausted and his
      hourly bucket full → Bob's POST is **429**, the form re-rendered with *"You have sent a lot of
      messages today. Please try again later."*, no row, no mail; Carol (same client IP) succeeds.
      Order is hourly → daily → listing: an hourly refusal consumes no daily token, and the AC-8/10/11
      "no token consumed" checks cover the daily bucket too. Config: 20 per 24 hours, `sliding_window`,
      default pool, key = the sender's user id.
- [ ] **AC-23 (L-26, Domain unit)** — `MessageText::firstMessage()` throws
      `InvalidMessageText::containsLink()` for each of: `http://x.y`, `HTTPS://example.org/a`,
      `ftp://h`, `www.example`, `WWW.Example`, `example.com`, `Example.COM/path`, `see example.com.`,
      `shop.example.co.uk`, `t.me/bassmax`, `bob@gmail.com`, `example．com` (full-width dot U+FF0E),
      `example。com` (U+3002), `exam\u{200B}ple.com`, `example\u{200B}.com`, `example.\u{2060}com`.
      It **accepts**: `e.g. the neck`, `i.e. yes`, `3.5mm jack`, `1.5 kg`, `v2.0`, `No.1`,
      `Sounds great.Thanks!`, `Is it still available?`, `+46 70 123 45 67`, `@bassmax`, a family emoji
      with ZWJ (`👨‍👩‍👧`), `community`, and — the recorded ceiling, asserted so it stays a
      decision — `пример.рф` and `example dot com`; the accepted text is
      returned **byte-for-byte** (the probe never alters it). `MessageText::fromString()` (the answer's
      door) accepts every one of the refused inputs above.
- [ ] **AC-24 (L-26 at the doors)** — Bob `POST /listings/P/contact` with `"Photos at example.com?"`
      → **422**, on the textarea *"Links aren't allowed in a first message."*, text kept; no row, no
      mail, no limiter token consumed. Ann answering with `"More photos: https://ann-guitars.example/p"`
      → 303; the answer mail's parts contain that URL (escaped in HTML).
- [ ] **AC-25 (L-27, L-28, Domain unit)** — `report($ann, $t)` sets `reportedAt()` = `$t`; a second
      `report($ann, $t2)` is a **no-op** (no exception, `reportedAt()` stays `$t`); `report($bob, …)`
      throws `NotTheSeller` and leaves it null; reporting an **answered** enquiry works; answering a
      **reported** enquiry works; neither changes the other's timestamp; `report()` records no event.
- [ ] **AC-26 (report at the door)** — Ann `POST /enquiries/E/report` with a valid token → **303**
      `/enquiries/E`, flash *"Thanks — your report was recorded."*; `reported_at` set; **no mail**;
      `GET /enquiries/E` shows *"You reported this message as spam on {date}."* and no report button
      (the answer form still shows if unanswered). A second POST → the same 303 and flash,
      `reported_at` unchanged. Bob, Carol (valid tokens via `mintToken()`), an unknown UUID and
      `not-a-uuid` → the AC-16 404, nothing written. Missing/wrong token → **422** (the enquiry page
      re-rendered with *"Your session expired. Reload the page and try again."*), nothing written.
      Anonymous → `/login`. `GET /enquiries/E/report` → **405** (the route is POST-only; no GET writes).
- [ ] **AC-27 (owner console)** — with Bob reported on 2 of 3 enquiries and Carol on 1 of 1,
      `muzbar:listing:spam-reports` exits 0 and prints Bob's row (`2`, `3`, last report time) above
      Carol's (`1`, `1`); a buyer with no reports is absent; with none at all it prints *"No spam
      reports."* Its output contains no email address (the fixture's are scanned); every statement it
      issues is a `SELECT` (recorder); `--limit=1` prints Bob only.

### Cross-cutting

- [ ] **AC-28 (privacy across the flow)** — over AC-6 + AC-17: no mail **to Ann** contains
      `bob@example.test` or Bob's id in any header or part; in the answer mail `ann@example.test`
      appears **only** in `Reply-To` (not in `To`/`Cc`/`Bcc`, not in either part); no rendered page of the flow (`/listings/P`,
      the contact form, `/enquiries/E`) contains either address or either user id. `PublicListingTest`'s
      `seller_id` statement scan (ADR-0029 AC-14) is **unchanged and green** — the public read still
      selects no `seller_id`.
- [ ] **AC-29 (nothing stored, nothing logged)** — `listing_enquiry`'s columns are exactly
      `id, listing_id, seller_id, buyer_id, sent_at, answered_at, reported_at` (`information_schema`;
      `reported_at` nullable) — no text
      column, ever. For the AC-6 and AC-17 requests, **no log record at any level** (a test
      `TestHandler` on every channel) contains the message text, `ann@example.test` or
      `bob@example.test`; every refusal in AC-8…AC-11, AC-13, AC-18, AC-19, AC-22, AC-24, AC-26 logs nothing at `error`
      and `RecordingSentryTransport` stays empty.
      *Amended 2026-12-01 (the test won, on purpose):* the framework's `security` channel logs
      `User was reloaded from a user provider (username=…)` at **debug** on every authenticated
      request, so the **addresses** are scanned in what can leave the box (the `app` channel, and
      every channel at warning+) — the `GoogleSignInPrivacyTest` rule; the **message text** is still
      scanned in every record on every channel. Every 404 logs the framework's
      `request.ERROR: Uncaught … NotFoundHttpException`, which the Sentry scrubber drops (ADR-0013
      d.3): that one record is allowed for 404s only; 422/429/409 log no `error`; Sentry stays empty
      for all.
- [ ] **AC-30 (context isolation)** — `ListingIsolationTest` green: nothing under `Domain/Listing` or
      `Application/Listing` imports Identity; `identity_user` is not named under
      `Infrastructure/Listing`; `listing_enquiry` is named only under `Infrastructure/Listing` (and the
      migration). `RelayForListing` lives in `Infrastructure/Identity/Integration/`.
      `SearchIsolationTest` additionally fails on `listing_enquiry`. `EnquiryId` and `BuyerId` join
      `UuidIdShapeTest`'s ring.
- [ ] **AC-31 (tests bite)** — each mutation fails a named test (recorded in the commit message):
      - (a) drop L-21 in `enquire()` → AC-4
      - (b) drop L-22 → AC-4 / AC-9
      - (c) L-22 compares the wrong ids (e.g. buyer vs listing id) → AC-4 / AC-9
      - (d) drop L-23 in `answer()` → AC-5 / AC-19
      - (e) drop L-24 → AC-5 / AC-18
      - (f) the enquiry mail sets `Reply-To` = the buyer → AC-6 / AC-28
      - (g) the answer mail omits `Reply-To` → AC-17
      - (h) the answer mail's `Reply-To` is the buyer (swapped) → AC-17 / AC-28
      - (i) `MessageText` uses `trim()` with PHP's default list → AC-2 (`"Hi\0"`)
      - (j) `MessageText`'s regex without `/u` → AC-2 (invalid UTF-8, NEL)
      - (k) `if (1 === preg_match(…))` instead of `0 !==` (a `false` from invalid UTF-8 passes) → AC-2
      - (l) `|raw` on the text in the HTML template → AC-15
      - (m) a limiter keyed by client IP → AC-13 (Carol refused)
      - (n) limiters consumed before the published check / form validation → AC-8 / AC-10
      - (o) the contact `GET` or the enquiry `GET` writes (e.g. creates the enquiry) → AC-7 / AC-16
      - (p) a text column on `listing_enquiry` (the text persisted) → AC-29
      - (q) the answering seller's id taken from the request body → AC-19
      - (r) answer saves **before** relaying → AC-21
      - (s) the exception message interpolates the input → AC-2
      - (t) the enquiry mail's body or headers name the buyer's address/id → AC-6 / AC-28
      - (u) the "Message the seller" link moved **inside** `article.listing` with an auth branch →
            AC-12 (the unchanged equality test)
      - (v) the daily limiter not consulted (or consumed before the hourly refuses) → AC-22
      - (w) the daily limiter keyed by client IP → AC-22 (Carol refused)
      - (x) drop L-26 from `firstMessage()` → AC-23 / AC-24
      - (y) `SendEnquiryHandler` calls `fromString()` (no link rule) → AC-24; `AnswerEnquiryHandler`
            calls `firstMessage()` (rule on the answer) → AC-24
      - (z) the probe skips the dot folding or the `\p{Cf}` removal → AC-23 (full-width / zero-width)
      - (aa) the bare-domain rule accepts any letter TLD instead of the list → AC-23
            (`Sounds great.Thanks!`)
      - (ab) the probe's folded text is what gets returned/sent → AC-23 (byte-for-byte, ZWJ emoji)
      - (ac) drop L-27 in `report()` → AC-25 / AC-26
      - (ad) a second report throws or overwrites `reported_at` → AC-25 / AC-26
      - (ae) the report route accepts `GET` → AC-26 (405)
      - (af) a report sends a mail, or blocks `answer()` → AC-25 / AC-26
      - (ag) the console command joins `identity_user` / prints an address, or writes → AC-27
- [ ] **AC-32** — `make check` green, `make test` passes **twice in a row**, Deptrac 0 violations with
      `--fail-on-uncovered`, `make migration.make` empty after T8, CI-mode run
      (`php -d zend.assertions=-1 vendor/bin/phpunit`) green, `docker compose ps` shows
      `messenger-worker` running after a dev restart.

---

## Failure contract

| Condition | Expected behaviour | Kind |
|---|---|---|
| Blank message (after trimming spaces, tabs, line breaks) | 422, on the textarea: *"Write a message."* Nothing written, no token consumed. | user error |
| Over 2000 characters | 422: *"Keep your message under 2000 characters."* | user error |
| Control character (other than line break/tab) or invalid UTF-8 | 422: *"Your message contains characters we can't send. Remove them and try again."* (input scrubbed on re-render) | user error / tampering |
| Missing/invalid CSRF token | 422, the form's CSRF error; nothing written; no token consumed. | tampering |
| A link in a first message (L-26) | 422, on the textarea: *"Links aren't allowed in a first message."* No token consumed. | anti-spam |
| A link-shaped false positive (`call.me`, `deal.com` typed without a space after a full stop) | The same 422; the sender adds a space. Accepted ceiling (plan D14). | by design |
| A disguised link (`example dot com`, homoglyphs, an unlisted TLD) | Sent. Accepted ceiling; the seller can report it. | by design |
| Listing is a draft, withdrawn, unknown or malformed id | The public page's one 404, for `GET` and `POST`, for everyone. | not public |
| Listing withdrawn between the form's load and the POST | The POST is the same 404 (the published check runs per request). | race |
| Listing withdrawn *during* the POST (after the aggregate was read) | The enquiry is saved and relayed; the seller can still answer (Q5). Accepted: no lock, no harm. | race |
| Sender is the listing's seller (L-22) | 422 root error *"This is your own listing."* | user error |
| Sender over 10 enquiries in a sliding hour | 429, form re-rendered: *"You have sent a lot of messages in the last hour. Please try again later."* | abuse |
| Sender over 20 enquiries in a sliding 24 h | 429: *"You have sent a lot of messages today. Please try again later."* (hourly token spent — accepted) | abuse |
| Listing over 20 enquiries in a sliding 24 h | 429: *"This listing has received a lot of messages today. Please try again later."* (the sender's token is already spent — accepted) | abuse |
| Anonymous on any contact/enquiry route | Firewall entry point → `/login`, target stashed (ADR-0015). | authz |
| `/enquiries/{id}` by anyone but its seller, unknown or malformed id | One identical 404. | authz |
| Report by anyone but the seller / unknown / malformed id | The AC-16 404; nothing written. | authz |
| Second report (L-28), incl. a double-click | 303 with the same flash; `reported_at` keeps the first time. | idempotent |
| Report with a missing/invalid CSRF token | 422, the enquiry page with *"Your session expired. Reload the page and try again."*; nothing written. | tampering |
| Second answer (L-24), incl. a double-click | 409, *"You answered on {date}."* — **unless** both requests passed the check before either saved: then the buyer gets **two** identical answer mails (plan D6; accepted, benign). | concurrency |
| Relay fails while **sending** (queue write, template, seller account missing) | 500, logged at `error` with ids only → Sentry. The `listing_enquiry` row already exists and is **inert** (no mail references it; the seller never learns of it). The buyer retries; the limiter token is spent. | dependency |
| Relay fails while **answering** | 500, logged with ids only. Nothing saved (`answered_at` NULL) — the seller retries (AC-21). | dependency |
| SMTP refuses in `messenger-worker` | Retries, then the `failed` transport (ADR-0010) — **with the message text inside the serialized mail**. Visible via `messenger:failed:show`; never pruned (CLAUDE.md). | dependency |
| Seller or buyer account later deleted (future) | Enquiry rows orphaned (no FK, ADR-0009); the erasure design deletes them (plan §Data). An answer to an enquiry whose buyer is gone → the relay's 500 path. | deferred |
| Seller replies to the *enquiry mail* in their mail client | Goes to `MAILER_FROM` and is lost; the mail's first line says *"Don't reply to this email — use the button below; that keeps your address private until you choose to answer."* | by design (no inbound) |
| Deploy window: code before migration | Only the two POSTs (and `/enquiries/{id}`) 500 until `migrate`; the public page does not touch the table. | deploy |
| Redis down | Limiters and sessions fail → the usual 500. | dependency |

---

## Open questions for the owner

Each has a recommended default; the plan is written to the default.

- **Q1 — The relay's shape: answer through muzbar (B), or a fire-and-forget mail with `Reply-To` =
  the buyer (A)?**
  **Recommend: B** (plan D1). A is ~half the code — no table, no seller page — but it gives the
  seller the buyer's address **on receipt**, before anyone has answered, which contradicts the
  roadmap's *"neither side sees the other's address until the seller replies"*. B keeps it exactly,
  needs no inbound mail, and its only ceiling is that muzbar relays **one round**: after the answer it
  is plain email. If you accept A's asymmetry ("the buyer chose to write, so revealing them is
  consent"), say so and the slice drops `Enquiry`'s answer half, `/enquiries/{id}`, L-23/L-24 and the
  table.
- **Q2 — Store the message text?** **Recommend: no.** Nothing reads it after the mail is queued; not
  storing it means no erasure work, no dump exposure and no moderation surface. Cost: the seller's
  answer page cannot quote the question ("…we emailed you on {date}") — the seller has the mail open.
  Residual: the text sits in `messenger_messages` until delivered and in `failed` forever on a
  delivery failure (ADR-0010 amendment).
- **Q3 — Limits: 10 enquiries per sender per hour, 20 per sender per 24 h, 20 per listing per 24 h?**
  **Recommend: yes** (the daily sender cap is the owner's 2026-12-01 addition). A person comparing
  basses writes to a handful of sellers an hour; a niche listing getting 20 genuine messages a day is
  a good problem. Each is one config line to change. (The roadmap said "one more limiter"; it is
  three — two subjects, three numbers, the `rate_limiter.yaml` "two limits, two subjects" precedent.)
- **Q4 — Send the buyer a copy of their own enquiry?** **Recommend: no.** It doubles the mail volume
  (the Constitution's SMTP-cost risk) and the flash already confirms. Easy to add later in the relay
  adapter.
- **Q5 — May a seller answer after the listing is withdrawn?** **Recommend: yes** ("sorry, sold" is
  the commonest answer). The enquiry is about a listing that *was* public when sent (L-21); answering
  reads no listing state.
- **Q6 — Retention of `listing_enquiry`?** **Recommend: none now.** Rows hold four ids and two
  timestamps (who contacted whom about what); they go on the erasure list (ADR-0009 amendment). A
  pruning window (e.g. 180 days, ADR-0012's shape) is a later slice once there are rows to measure.
- **Q7 — The seller sees "Message the seller" on their own listing too** (the link is not per-user
  inside the page; L-22 refuses on POST). **Recommend: accept.** Hiding it needs `seller_id` in the
  public page's PHP (ADR-0021 d.10) or an extra per-user query for a cosmetic gain.
- **Q8 — Message length 1–2000 characters?** **Recommend: yes.** Long enough for a detailed question,
  short enough that one message is not a spam payload.
- **Q9 — The bare-domain rule: a fixed TLD list, or any `word.letters` token?** **Recommend: the
  list** (plan D14: ~25 common TLDs plus the country codes of muzbar's market, English-word TLDs like
  `.to`, `.no`, `.it`, `.us`, `.by` left out). "Any letters" catches more and refuses every
  `great.Thanks` typo; the list misses `.guitars` and `.рф` — the ceiling, with the report button as
  backstop. Growing the list is a one-line change.
- **Q10 — An email address in a first message (`bob@gmail.com`) trips L-26. Accept?** **Recommend:
  yes**, with the same wording. The relay exists so the buyer need not share their address, and
  "write me at …" is the usual first step of the off-platform scam. A buyer who wants to share it can
  once the seller answers.
- **Q11 — May a seller report an enquiry they already answered, and answer one they reported?**
  **Recommend: yes to both** (L-28): spam is sometimes recognised only after a polite "no thanks", and
  a mistaken report must not strand a real buyer. A report changes nothing else.
