# ADR-0035: Transactional mail through Resend, over plain SMTP

- **Status:** Accepted
- **Date:** 2026-12-04
- **Established by** the `phase2-gate` slice (plan D7, owner answer to Q3).
- **Changes Constitution §3:** the *Transactional email* row names Resend instead of
  "Postmark/SendGrid".
- **Amends nothing in [ADR-0010](./0010-event-delivery-and-transactional-mail.md)'s design** — the
  queue, the worker and the async-only rule are unchanged; only the relay behind `MAILER_DSN` is named.

## Context

Constitution §3 has named "Postmark/SendGrid" as the relay since day 0, without an ADR, and
§8 requires an **external** relay so a rejected or spam-flagged send never touches the VDS's own IP
reputation (shared with samolit). The owner's account is at **Resend**; `muzbar.com` was not yet
domain-authenticated there and DNS held A records only (2026-12-04). Resend refuses a `From` on an
unverified domain, so until the records below exist prod's account mail is refused at the relay
and lands in Messenger's `failed` transport.

The Phase 2 deliverability gate (roadmap item 15) needs SPF, DKIM and DMARC **aligned** on
`muzbar.com` at Gmail, Outlook.com and Yahoo (narrowed to Gmail and Yahoo by the owner on 2026-12-06 — phase2-gate AC-16).

## Decision

1. **Resend is the transactional relay**, reached through **Symfony Mailer's built-in SMTP
   transport**: `MAILER_DSN=smtp://resend:<api-key>@smtp.resend.com:587` (STARTTLS). No Composer
   package. The API key lives only in the box's gitignored `.env`, as the DSN's password.
2. **The sending domain is the subdomain `notifications.muzbar.com`, authenticated at Resend**
   (*amended 2026-12-06*: the first draft named `muzbar.com`; the owner verified the subdomain and the
   API key is scoped to it, so `MAILER_FROM=no-reply@notifications.muzbar.com`). DKIM TXT at
   `resend._domainkey.notifications.muzbar.com` (`d=notifications.muzbar.com`); Resend's Return-Path
   `rsend.notifications.muzbar.com` (a CNAME into Resend). Both **align with `From:` under DMARC's
   relaxed mode**, and `_dmarc.muzbar.com` (`sp=none`) governs the subdomain. A subdomain also keeps
   transactional reputation apart from the apex.
3. **DMARC `p=none` with `rua=`** reports to an address the owner reads, for the gate; raising it to
   `quarantine` after a clean month of reports is a follow-up, to be recorded in phase2-gate's ADR-0010 amendment (T17, after the gate runs).

## Alternatives

- **Postmark or SendGrid** (the Constitution's old names). Equivalent for our volume; no account
  exists, and nothing in the code depends on which one it is — a relay is a DSN.
- **Resend's HTTP transport** (`symfony/resend-mailer`). A dependency for what a DSN already does,
  and it would tie `MAILER_DSN`'s shape to one vendor's bridge. Rejected; revisit only if Resend's
  SMTP endpoint lacks something we need (webhooks for bounces arrive by HTTP either way).
- **Sending from the VDS directly.** Ruled out by Constitution §8.

## Consequences

- Switching relays stays a DSN + DNS change; this ADR is superseded, not the code.
- **Until Resend shows the domain *Verified*, account mail is refused.** After it verifies, retry
  with `messenger:failed:retry` (runbook §*Mail deliverability*). Never prune `failed`.
- The envelope sender is `MAILER_FROM` (`mailer.yaml`); Resend rewrites the Return-Path to
  `rsend.notifications.muzbar.com`, so bounces go to Resend, not to `no-reply@notifications.muzbar.com`. Bounce handling is not
  built.
- `muzbar:ops:mail-check` (phase2-gate) is the operator's proof after any relay or DNS change.
