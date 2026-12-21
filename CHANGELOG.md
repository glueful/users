# Changelog

All notable changes to the Glueful Users (Identity & Accounts) Extension will be documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [Unreleased]

## [2.8.0] - 2026-12-21

### Security
- **An emailed code allows five attempts.** Email-verification and password-reset codes had no
  limit of their own. Attempts are now counted on the code, before it is checked and with an
  atomic cache operation, whatever address they come from; after the fifth wrong one the code is
  dead and a new one must be requested. This covers codes stored in the file fallback too.
- **A code works only for what it was sent for.** Email-verification and password-reset codes
  shared one slot per address, so each was accepted for the other and sending one replaced the
  other. `POST /auth/verify-otp` takes the same requests as before: `purpose=password_reset` for a
  reset code, no purpose for an email-verification code.

### Changed
- **Wrong codes no longer block the password reset after three attempts.** Three wrong codes for
  an address, from anyone, stopped its reset mails for 30 minutes. Now it takes fifty within an
  hour on codes of the same purpose; then none are sent or accepted for up to an hour. The same
  limit now applies to email-verification codes.
- `POST /auth/resend-otp` sends a code for the same purpose as the last one sent to the address,
  so a client can keep calling it from its reset screen with only the `email`. It also accepts
  `purpose` (`password_reset` or `email_verification`). It always sent an email-verification code.

### Fixed
- The password-reset email's heading read "Password reset requested for", an unfinished sentence.
  It is now "Password reset requested".

### Upgrade notes
- Password-reset codes sent before the upgrade (valid for 15 minutes) are not accepted after it;
  the user requests a new one.
- Password-reset codes are now cached under `password_reset_otp:` instead of
  `email_verification:`. Only tests that write codes into the cache directly need a change.

## [2.7.0] - 2026-12-03

### Fixed
- **Switching 2FA, user lookup or the user list off now removes their routes under the route
  cache.** `UsersServiceProvider` loaded `routes/2fa.php`, `routes/user-lookup.php` and
  `routes/user-list.php` behind plain `config(...)` checks, and the route cache's signature does
  not cover `.env` values. Turning `TWO_FACTOR_ENABLED`, `USERS_USER_LOOKUP_ENABLED` or
  `USERS_USER_LIST_ENABLED` off kept the routes live until the route cache was cleared, so an
  opted-out lookup or list endpoint stayed reachable. They are now framework route switches
  (`auth.two_factor.enabled`, `users.user_lookup.enabled`, `users.user_lookup.list.enabled`, all
  default off), whose values are part of the cached table's signature; flipping one rebuilds
  the table. The list still needs both the lookup and list switches on.

### Upgrade notes
- Requires `glueful/framework` ^1.96.0 (route switches). On an older framework the provider's
  `register()` fails.
- No configuration changes: the same config keys and env vars, with the same defaults.

## [2.6.0] - 2026-12-03

### Upgrade notes
- `Models\User::$email` is now `?string`. Code that reads it as a string must handle `null`.
- `TwoFactorService::beginLogin()` now throws `EmailRequiredException` (422) when the user has
  no email. It used to throw `InvalidArgumentException` when `email` was absent, and sent the
  PIN to an empty address when `email` was `''`, which is what the framework's login passes.
- No migration. `users.email` has been nullable, with a separate unique index, since migration
  001. Only `create()` required an address.

### Added
- **Accounts without an email.** `UserRepository::create()` now needs only `username` and
  `password`. A missing, null or blank `email` is stored as `NULL`, and any number of accounts
  can have none. A present email is still validated and must be unique. `update()` also stores
  a blank email as `NULL`.
- `Glueful\Extensions\Users\Exceptions\EmailRequiredException` (422, carries the user uuid).
  Email two-factor throws it for an account without an email: `beginEnable()`, so
  `POST /2fa/enable`, and `beginLogin()`. The second factor is never skipped. The flows that
  start from an address the caller sends (verify email, OTP, forgot/reset password) can't reach
  such an account, so they behave as for an unknown address.

### Changed
- `UserRepository::update()` refuses to clear the email of an account with two-factor on, by
  throwing `EmailRequiredException`. Without an address, its login challenge could not be sent.
- `php glueful 2fa:enable` refuses an account without an email instead of enabling 2FA the
  account could never complete.

### Fixed
- `php glueful security:reset-password` now resets by uuid instead of email,
  so it works for an account without an email.

## [2.5.6] - 2026-11-03
### Fixed
- `UserProvider` now carries `email_verified_at` in the identity's claims, so the core login's
  user block (and the response's OIDC `email_verified`) reflects a confirmed address instead of
  reporting false on every login. Framework 1.91.6 reads the claim; on an older framework the
  claim is simply unused and nothing changes.

## [2.5.5] - 2026-10-30
### Fixed
- `verify-email`, `verify-otp`, `resend-otp`, `forgot-password` and `reset-password` documented no
  request body, so the generated OpenAPI document (and any client built from it) had no idea which
  fields to send. Each now carries `#[ApiRequestBody]` with a documentation-only DTO
  (`EmailInputData`, `VerifyOtpInputData`, `ResetPasswordInputData`); the handlers are unchanged.

## [2.5.4] - 2026-10-29
### Fixed
- updated glueful/framework requirement to ^1.91.3.

## [2.5.2] - 2026-10-29

### Fixed
- `UserRepository::usernameExists()` and `emailExists()` ignored their `$excludeUuid` argument in
  the worst way: the exclude was passed to `count()` as `['uuid' => ['!=', $uuid]]`, which the array
  form of `where()` binds as an equality against the whole array, so the query matched nothing and
  every call with an exclude reported the value as free. A member re-saving their own username was
  fine; checking whether a handle belonged to *someone else* always said no. Both now build the
  query with explicit `where()` calls.

## [2.5.1] - 2026-10-28

### Fixed
- A cookie-transport login that needs a second factor can finish with cookies: `POST /2fa/verify`
  takes the same `auth_transport: "cookie"` field as `POST /auth/login`. With it, and while the
  framework's browser-session transport is enabled, a login challenge completes by setting the
  session cookies and returns a body without the access/refresh tokens; without it (or with the
  transport disabled) the response is the bearer session as before. Needs framework 1.91+ for the
  cookie path; on older frameworks the field is ignored.

## [2.5.0] - 2026-09-22

### Added
- `EmailVerification::sendPasswordResetEmail()` takes an optional template name (default
  `password-reset`), so a host can send its own audience's reset mail through its own registered
  template.

## [2.4.0] - 2026-08-17

### Added
- Declares the Glueful schema manifest (migration descriptors, requires.extensions, structural
  verifier); requires framework >=1.79.0 for schema-on-enable participation. Migrations are now
  registered by the manifest, not by provider boot.


## [2.3.2] - 2026-07-01

### Fixed
- **`security:reset-password` is runnable again.** Its `--notify` option declared the shortcut `-n`,
  which collides with Symfony's reserved global `-n/--no-interaction`. Symfony threw
  `An option with shortcut "n" already exists` when merging the command definition with the
  application's — on both run and `help` — so the command could not be invoked at all. Dropped the
  `-n` shortcut; the `--notify` long option is unchanged.

## [2.3.1] - 2026-06-30

### Fixed
- **New profile rows now get their own `uuid`.** `updateProfile()` runs with `user_uuid` as the
  working primary key, so `BaseRepository::create()` — which only generates the *primary key* — never
  populated the profile row's own `uuid` (`profiles.uuid` is NOT NULL + UNIQUE). It now generates one
  via `Utils::generateNanoID()` when creating a profile, and only when absent so updates never
  overwrite an existing uuid. Affects every caller that creates a profile (e.g. admin user creation
  and CSV import).

## [2.3.0] - 2026-06-24

### Added
- **`UserRepository::softDelete()` / `restore()`** — data-access primitives for marking a user row
  deleted (and reversing it) via the store's `deleted_at` convention, so a soft-deleted account drops
  out of `/me` and `/users` (which scope `users.deleted_at IS NULL`) while the row is preserved.
  `softDelete()` overrides the status-column variant inherited from `BaseRepository` to match this
  store's timestamp soft-delete. These are primitives only — the consuming app owns the policy (who
  may delete, self-delete guards, cascades). Pairs with the existing `create()`/`update()`/
  `emailExists()`/`usernameExists()` so an app can build admin user management without reaching into
  the `users`/`profiles` schema.

## [2.2.0] - 2026-06-24

### Added
- **User read payloads can now carry extension-owned fields (e.g. roles).** `/me`, `/users` and
  `/users/{uuid}` now run every service tagged `users.record_enricher` (framework 1.62.0's
  `UserRecordEnricherInterface`) over the records they return and merge the result into each one —
  matched by `uuid`, after projection, in one batched pass. This lets glueful/aegis attach a user's
  `roles` (so an admin sees them inline, no second request) without this package depending on it; any
  app without an enricher is unaffected (no-op). Requires framework `^1.62.0`.

### Changed
- **`GET /users` now returns the framework's flat pagination envelope.** The list response wrapped its
  rows and metadata in a custom `{ "data": { "items": [...], "pagination": {...} } }` shape; it now
  matches every other paginated Glueful endpoint (e.g. Aegis `/rbac/roles`) — the rows are the `data`
  array and the pagination meta (`current_page`, `per_page`, `total`, `last_page`, `has_more`, `from`,
  `to`, …) sits at the response root, via `Response::successWithMeta()`. `ProfileResponder::buildList()`
  now returns the flat shape (projected rows in `data` + top-level meta). Clients reading
  `data.items` / `data.pagination` must switch to `data` + the root-level meta keys.

### Fixed
- **`/me`, `/users`, `/users/{uuid}`, `/auth/*` and `/2fa/*` no longer 500 with "Service … not found".**
  None of the extension's controllers (`AccountController`, `TwoFactorController`, `UserController`) were
  registered in `UsersServiceProvider::services()`. The framework router resolves a route's
  `[Controller::class, 'method']` handler via `container->get($class)` with **no autowire fallback**, so
  hitting any of these routes threw a container "not found" (500) the moment the controller had to be
  built. All three are now registered (`autowire => true`). This surfaced once the permission gate
  started passing (framework 1.61.2) — previously the 403 masked it.

### Fixed

- Remove the extension's own `users.view` catalog declaration. `users.view` is a framework
  `CORE_PERMISSION` already registered in the permission catalog under `glueful/framework`, so
  declaring it again in `UsersServiceProvider::permissions()` raised a `DuplicatePermissionException`
  on boot (breaking `generate:openapi` and app start). The endpoints still guard on `users.view` via
  `#[RequiresPermission]`; only the redundant declaration is gone.

## [2.1.0] - 2026-06-23

### Changed

- **The user-read permission slug is renamed `users.read` → `users.view`** to follow the framework's
  `category.action` naming convention (`PermissionStandards::PERMISSION_USERS_VIEW`) and align with the
  slug Aegis already seeds. The `GET /users/{uuid}` and `GET /users` endpoints now require
  `users.view`, and the catalog declaration in `UsersServiceProvider::permissions()` declares
  `users.view`. Note: re-grant any role that previously held `users.read`.

## [2.0.0] - 2026-06-23

### Changed

- **BREAKING: all extension routes are now versioned under the API prefix** — `/auth/*` →
  `/v1/auth/*`, `/me` → `/v1/me`, `/users*` → `/v1/users*`, `/2fa/*` → `/v1/2fa/*`.
  `UsersServiceProvider::boot()` now wraps its route loading in `api_prefix()`, matching how the
  framework versions its own routes (`RouteManifest`) and honouring `API_USE_PREFIX` /
  `API_VERSION_IN_PATH`. Previously these routes registered raw, leaving account/2FA/user
  endpoints unversioned while the framework's own `/v1/auth/login` was versioned. Update any
  client to the versioned paths.

## [1.1.1] - 2026-06-16

### Fixed

- Register migration paths during provider boot so `migrate:run` sees the identity
  schema through the same CLI lifecycle used by other extension migrations.
- Register route files during provider boot so users routes follow the same runtime
  wiring lifecycle as other route-owning extensions.

## [1.1.0] - 2026-06-14

### Added

- Typed response DTOs `TwoFactorChallengeData` and `OtpDispatchData`, returned from the
  two-factor challenge and OTP-dispatch endpoints. Response envelopes remain byte-identical
  via `HasResponseMessage`.

### Changed

- Migrated OpenAPI documentation to the framework 1.57.0 reflect generator. Route
  documentation (summaries, query parameters, request-body fields and response codes)
  is now expressed as typed `#[ApiOperation]`, `#[QueryParam]` and `#[ApiResponse]`
  attributes on the controller methods; the now-inert route-file docblocks were removed.
  Docs-only — no runtime behaviour changes.
- Raised the minimum framework requirement to `^1.57.0`.

## [1.0.1] - 2026-06-13

### Fixed

- Require a purpose-bound, single-use reset token for `POST /auth/reset-password`; `POST /auth/verify-otp` now returns that token when called with `purpose=password_reset`, closing the email-only password reset takeover path.
- Revoke active framework sessions for the user after a successful password reset.
- Add route-level rate limits to `POST /auth/forgot-password` and `POST /auth/reset-password`.
- Cap failed 2FA PIN attempts per challenge and consume the challenge after repeated wrong codes.
- Read and consume file-based OTP fallback records during OTP verification.
- Guard password reset token consumption with an atomic consumed marker and log when session revocation cannot run because the session store is not bound.
- Hard-deny additional sensitive account fields (`two_factor_secret`, `remember_token`, `provider_id`) from profile projection.
- Align 2FA route registration and service defaults on `auth.two_factor.enabled`.
- Keep SAML/LDAP provisioning writes within the canonical `users` and `profiles` schemas.

## [1.0.0] - 2026-06-05

### Added

#### Account read endpoints

- **`GET /me`** — the authenticated principal's account + nested `profile`, always on (auth required). Returns config-driven, safe-by-default columns with REST dot-path field selection (`?fields=id,email`, `?fields=email,profile.first_name`).
- **`GET /users/{uuid}`** — another user's account + public profile. Off by default (`USERS_USER_LOOKUP_ENABLED=true`); requires the `users.read` permission. Uses the narrower `users` audience (no email by default).
- **`GET /users`** — paginated list of users + nested public profile. Off by default (requires both `USERS_USER_LOOKUP_ENABLED=true` and `USERS_USER_LIST_ENABLED=true`); requires `users.read`. Supports `?page`/`?per_page` (clamped, max 100), per-item `?fields=`, and `?filter[...]`/`?sort`/`?search` over username + profile name. Email filtering/search is gated behind `USERS_USER_LIST_ALLOW_EMAIL_FILTER`; `status` is not filterable by default. Soft-deleted profiles can never affect membership or ordering.
- **`users.read` permission** declared in the framework permission catalog (`UsersServiceProvider::permissions()`).
- **Config (`config/users.php`)** — registered via `mergeConfig('users', …)` (requires `glueful/framework ^1.50.1`): per-audience exposable columns (`account_fields`/`profile_fields` for `me` vs `users`), the `user_lookup.enabled` gate, and the `user_lookup.list` block (`enabled`, `allow_email_filter`, `per_page`, `default_sort`). Apps override by copying the file into their own `config/`.

##### Internals

- `ProfileFieldResolver` — pure column resolution: configured ∩ real columns − hard denylist (`password`/`deleted_at`; `user_uuid` for profiles), forces `uuid`, builds the dot-path allow-list.
- `PayloadProjector` — local, prune-only REST dot-path projection with one-level `profile.*` nesting (no framework field middleware; disallowed/unknown fields are omitted, never a 400; an all-disallowed selection yields `{}`, not the full payload).
- `ProfileResponder` — resolves columns, reads explicit-column rows, merges nested profile, and projects (`build()` for single, `buildList()` for paginated).
- `UsersListQueryFilter` — `QueryFilter` subclass mapping public field names to qualified columns and guarding every profile predicate with `profiles.deleted_at IS NULL` (custom `filterProfile*()` methods, `whereRaw` per-branch search guards, `orderByRaw(CASE …)` sort guards).
- `UserRepository::findAccountRow()`/`findProfileRow()` (explicit columns, soft-delete scoped) and `paginateUsersWithProfiles()` (aliased single LEFT JOIN, no N+1).

#### Identity & account lifecycle (foundation)

- First-party **user store** (`users` + `profiles` tables, migrated at `IDENTITY` priority) and `UserRepository`.
- **Identity seam** — `UserProvider` adapts the store to the core `UserProviderInterface` (aliased so core auth resolves it).
- **Account lifecycle endpoints** (`/auth` prefix) — email verification (OTP) and password recovery (forgot/reset), extracted from core `AuthController`.
- **Email-PIN two-factor authentication** (`/2fa`, enabled via `auth.two_factor.enabled`) — `enable`/`verify`/`disable`, backed by `TwoFactorService` implementing the core `TwoFactorServiceInterface`, plus `twofactor:*` CLI commands.

### Notes

- Pre-1.0 extension; nothing released yet. Requires `glueful/framework ^1.50.1` (for the `mergeConfig()` fix). `glueful/email-notification` is a soft suggest (registers the `email` channel used by password-reset/verification delivery).
