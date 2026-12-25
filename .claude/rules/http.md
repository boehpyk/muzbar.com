---
paths:
  - "src/src/Infrastructure/**/Http/**"
  - "src/src/Infrastructure/Identity/Security/**"
  - "src/config/packages/security.yaml"
  - "src/config/routes/**"
  - "src/templates/**"
  - "src/assets/app.js"
---

# Routes, redirects, the intended action and the login overlay

- **A route requirement's failure mode is a bare 404 that no `catch` can convert.** `{token}` on
  `/reset-password/{token}` is deliberately only `[^/]+`, with the format gate living in the
  `ResetToken` value object, so a mangled token reaches the controller and gets the same neutral
  invalid-link response as an unknown one. A stricter `requirements` regex would dead-end exactly the
  people who need the form (mail clients hard-wrap long lines) and would make the controller's
  `InvalidResetToken` arm dead code. **Nothing will tell you**: every test using a well-formed token
  passes with the strict regex in place.
- **The session target path has exactly one writer and every reader goes through `HttpUtils`.**
  The writer is `SecurityController::login()` on `GET`, behind `IntendedActionPath::fromUntrusted()`.
  A new writer must use that validator; a reader that does `new RedirectResponse($target)` on a
  session value is an open redirect (`GoogleAuthenticator` did, until ADR-0015). "Starts with `/`" is
  not a defence: **browsers strip TAB/CR/LF from URLs and read `\` as `/`**, so `/\t/evil.example`
  *becomes* `//evil.example`, and `%2F`/`%5C`/`%09` do the same after a downstream decode. Symfony's
  own `_target_path` **POST** parameter is a second door we cannot remove; it is safe only because
  `HttpUtils` absolutises and host-checks, and `IntendedActionRedirectTest` proves it.
- **An anonymous `GET` of any protected route overwrites the stashed target** (the firewall entry
  point is a writer too). A test that "probes" `/account` to check it is signed out silently replaces
  the intended action — read `_security_main` from the session instead.
- **The intended action lives only as long as the session: PHP's default 1440 s idle lifetime**
  (`RedisSessionHandler` has no `ttl`, nothing sets `session.gc_maxlifetime`). A registrant who takes
  longer to click the verification link lands on `/account`. Not a bug in the redirect.
- **To make a future action link an overlay trigger** ("Sell Gear"), copy the layout's "Profile"
  link: `<a href="{{ path('app_login', {_target_path: path('app_<action>')}) }}" data-auth-overlay>`.
  Without JS it is an ordinary link; the target is generated from the route, never typed. Protect the
  route itself too, so the entry point covers direct visits — with an **anchored** `access_control`
  regex (`^/profile(/|$)`, not `^/profile`, which would also lock a future public `/profiles/{slug}`). The overlay's background fetch of
  `/login` renders (and so consumes) flash messages on a page whose layout is discarded.
- **A template must not reference a route that does not exist yet** — `path()` throws at render, so
  the withdraw form landed with the withdraw route, not with the edit page that shows it.
