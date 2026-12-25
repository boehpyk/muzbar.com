---
paths:
  - "src/src/Domain/**"
  - "src/src/Application/**"
---

# Domain and Application code, value objects, ports

**Structurally identical aggregates still do not share a base class.** `PasswordResetRequest` is ~80%
the same file as `EmailVerificationRequest` and shares no supertype with it. They share a *shape*,
not *behaviour*, and they differ on **four** rules — replay refused vs absorbed, reissue invalidating
vs not, the GET mutating vs burning, and the save order. Any guess a base class made on those would
be right for one subclass and a latent security bug in the other. **Every one of the four carries a
comment at its call site saying *why* it is inverted**, and that rule generalises: when a new file
deliberately contradicts an existing one, the contradiction is the thing that needs the comment.


**Shared code is a trait; a shared type is a decision** (ADR-0009, 2026-11-21 amendment). A new id
value object is `final readonly class XId { use UuidIdShape; private static function
malformed(string $value): InvalidXId { return InvalidXId::malformed($value); } }`, with its own
exception in its own context — **never a copy, never a base class** (a base's `self` is the base, so
`XId::equals(UserId)` would quietly return `false`). Add it to `UuidIdShapeTest`'s ring.

- **`mb_strtolower` can lengthen a string** — full Unicode case mapping turns "İ" (U+0130) into two
  code points, so a 100-char label made a 101+-char key and a SQLSTATE 22001 (uncaught: not a unique
  violation). A stored case-folded key uses `mb_convert_case(…, MB_CASE_LOWER_SIMPLE)` (1:1). Likewise
  a read model's SQL cast must hold the VO's whole range: `NumberRules` bounds are PHP int64, so
  `::bigint`, never `::int`. Both found by `/verify`, not by the suite.
- **Symfony compiles services lazily: a missing adapter fails only when something resolves the
  service.** `cache:warmup` and a green Domain/Application suite prove nothing about the graph — the
  C-13 guard injected a port with no adapter yet, and stayed silent until `CategoryAdminController::
  delete` was hit (26 errors). Land a new port dependency **with** its adapter.
- **A domain exception cannot have a `$code` property** — `\Exception` already declares `protected
  $code` (the int), so a promoted `private readonly AttributeCode $code` is a compile-time fatal (access level and
  type both clash).
  Store it as `$attributeCode` and expose `code(): AttributeCode` (`AttributeCodeAlreadyTaken`).
- **A `readonly class` cannot use a trait whose property is not declared `readonly`** — a fatal
  error at class load, not a lint. `UuidIdShape`'s promoted property says `private readonly` for
  that reason; keep it.
- **A free-text VO must refuse control characters and invalid UTF-8, not just count length.**
  pdo_pgsql **truncates a string at NUL** (`"Gi\0tar"` is stored as `"Gi"`, under L-3, and the row then
  500s on every hydration), and invalid UTF-8 is SQLSTATE 22021 — an uncaught `DriverException`.
  `CategoryName`'s `/\p{Cc}/u` is the rule; a paragraph field allows `\t\n\r` only. Found by `/verify`.
