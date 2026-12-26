---
paths:
  - "src/src/**/*PersonalData*"
  - "src/src/**/*Erase*"
  - "src/src/**/*QueuedMail*"
  - "src/src/Application/**/Command/**"
  - "src/migrations/**"
  - "src/src/Infrastructure/**/Persistence/Doctrine/mapping/**"
  - "src/config/packages/messenger.yaml"
  - "src/tests/**/*Erasure*"
  - "src/tests/**/*Eras*"
---

# GDPR erasure

**Erasure** ([ADR-0044](../../docs/adr/0044-erasure-identity-orchestrates-each-context-deletes-what-it-holds-the-account-row-last.md);
runbook docs/infrastructure.md §*GDPR erasure*):

- **A new table fails `ErasureCompletenessTest` until it is classified.** If it can hold anything about a person,
  delete it in its context's `PersonalDataHolder` *and* give Ann a row in the fixture; only otherwise add it to
  `HOLDS_NO_PERSON`. A new **column** holding a person in an exempt table is caught by nothing.
- **It sees tables, not files.** A context that stores a member's pictures deletes the files in its own
  `PersonalDataHolder`, with its own test (`ListingPersonalData`, `DirectoryPersonalData`). Article pictures belong to no person.
- **There the files go before the rows, against M-4 and on purpose** (ADR-0047): with the row gone first, a crash leaves the
  photos public until the sweep, and a second run cannot find them. `FOR UPDATE` first, so a photo being added is seen.
- **It classifies tables, not message types.** `messenger_messages` also holds `MatchSearchAlerts`, which carries
  the seller's id and stays in `failed` forever (found by `/verify`). A new queued message that names a person
  must be findable by their id or address, and gets a queued + `failed` copy in the fixture.
- **A refusal test counts the person's content, not only the account** — with the confirmation checked after the
  holders, everything was gone, the answer was 422 and the tests were green.
- **Table names in a holder are literals**, or `IdentityIsolationTest`'s scan cannot see them.
- **A write racing an erase leaves an orphan a re-run cannot reach** (404). An orphaned published listing aborts
  every renewal-reminder run: run the runbook's orphan query after an erase.
- **Delete what is found through a row before that row; `identity_user` last.** Never an event, never one
  transaction across contexts, never the account first.
- **`DbalQueuedMail` is coupled to Messenger's `PhpSerializer`** (slash-escaped, base64 when not UTF-8). A
  serializer change must change it; `QueuedMailTest` writes through the real transports.
- **Dropping `prelaunch_signup` must drop its line in `DoctrineUserRepository::erase()`**, or every erase is a 500.
- **Backups are not reached**: after restoring a dump, erase again whoever was erased since it was taken.
