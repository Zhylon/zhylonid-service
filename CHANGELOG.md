# Changelog

All notable changes to this package are documented here.
Format loosely follows [Keep a Changelog](https://keepachangelog.com/), versioning is semver.

## [Unreleased]

## [2.3.1] - 2026-12-07

### Fixed
- `resolveGithubUser()`: 409 `email_unavailable` (the GitHub email belongs to a deleted, verified
  account) now throws `EmailUnavailableException`, like `registerUser()`, regardless of
  `on_failure`. Before, it failed as `unexpected_status` (409) and returned `null` with
  `on_failure=allow`. A 409 with another code still fails as `unexpected_status`.

## [2.3.0] - 2026-12-06

Registration from an app's own sign-up form, email verification reports and account activation.
No breaking changes. Needs a ZhylonID release with `POST /api/internals/users`, the
`email-verification` and `activation` endpoints and the `activated` field; with an older ZhylonID
the new methods fail as `unexpected_status` (404) and `activated` is `null`.

### Added
- `ZhylonIdRegistrationContract`, implemented by `ZhylonIdManager` and bound to the same instance
  (also on the facade). A separate interface, so existing implementations and test doubles keep working:
  - `registerUser($name, $email)`: returns `RegistrationResult` (`status`, `created`, `user`,
    `hasUser()`, `requiresLogin()`) with enum `RegistrationStatus` (`Created`, `Existing`,
    `RequiresLogin`). `RequiresLogin` carries no user. Parsed strictly (status, `created` flag and
    HTTP status must match). 409 `email_unavailable` → `EmailUnavailableException`, 422 →
    `InvalidArgumentException` with the error codes only.
  - `markEmailVerified($zhylonId)`: returns `VerificationReportStatus` (`Verified`,
    `AlreadyVerified`, `Restored`) or `null` for an unknown user; 410 `user_deleted` →
    `ZhylonIdUserDeletedException`.
  - `requestActivation($zhylonId)`: returns `ActivationRequestStatus` (`Sent`, `AlreadyActivated`)
    or `null` for an unknown user.
  - All three always fail closed (`ZhylonIdUnavailableException`), regardless of `on_failure`.
- `ZhylonIdUser::$activated` (`?bool`, `null` when ZhylonID does not send it), filled from lookup,
  `getUser()`, registration and GitHub resolve.
- Command `zhylon-id:push-verifications {--dry-run}`: reports verified local users that were not
  reported yet and marks them after ZhylonID confirmed. Config `verification.verified_column`
  (default `email_verified_at`) and `verification.reported_column` (required, no default).
- `zhylon-id:sync-users`: optional `sync.org_column` and `sync.activated_column` (off by default).
  When set, created users get the personal organization uuid and activation state, and users that
  already have a `zhylon_id` are refreshed via `getUser()`. New option `--no-refresh`.

### Changed
- Docblocks, README and UPGRADE no longer point to internal ZhylonID documents.

## [2.2.0] - 2026-11-28

"Sign in with GitHub" for apps with their own registration. No breaking changes.
Needs a ZhylonID release with `POST /api/internals/users/github/resolve`; with an older ZhylonID
the call fails as `unexpected_status` (404).

### Added
- `ZhylonIdGithubContract::resolveGithubUser($githubAccessToken)`, implemented by `ZhylonIdManager`
  and bound to the same instance (also on the facade). A separate interface, so existing
  implementations and test doubles of `ZhylonIdServiceContract` keep working.
- Returns `GithubResolution` (`status`, `created`, `user`, `canSignIn()`, `requiresLogin()`) with enum
  `GithubResolutionStatus` (`Existing`, `Linked`, `Created`, `RequiresLogin`). `user` is a `ZhylonIdUser`
  as from the lookup, `null` only for `RequiresLogin`. The response is parsed strictly: an unknown
  status, a `created` flag that does not match the status, or a missing user is a failure.
- Exceptions `GithubTokenInvalidException` (422 `github_token_invalid`), `GithubEmailUnverifiedException`
  (422 `github_email_unverified`) and `GithubUnavailableException` (503 `github_unavailable`), all extending
  `GithubResolveException`. Thrown regardless of `on_failure`.
- Any other failure follows `on_failure` like the lookup (`block` throws `ZhylonIdUnavailableException`,
  `allow` returns `null` plus a warning). The GitHub token is never logged or put into exception messages.

## [2.1.0] - 2026-11-22

Organizations owned by ZhylonID and their slugs. No breaking changes.
Needs a ZhylonID release with the internal organization endpoints, `personal_org_uuid` and slugs;
with an older ZhylonID the new user fields are `null` and the organization methods fail as `unexpected_status`.

### Added
- `ZhylonIdOrganizationsContract`, implemented by `ZhylonIdManager` and bound to the same instance
  (also on the facade). A separate interface, so existing implementations and test doubles of
  `ZhylonIdServiceContract` keep working:
  - `getOrganization($uuid)`: `GET /api/internals/organizations/{uuid}`, `null` for an unknown or personal organization.
  - `getUserOrganizations($zhylonId)`: the organizations of a user with the user's role, all pages.
  - `getOrganizationMembers($uuid)`: owner and members (`zhylonId`, `role`), all pages.
  - `syncOrganizations($organizations, $dryRun)`: one-time import, returns an `OrganizationSyncReport`
    (`isClean()`, `resultFor()`, `organizationIdFor()`, `organizationSlug` per result). `provider`
    defaults to `zhylonid-service.sync.provider`.
- Data objects `ZhylonIdOrganization` (with `slug`), `OrganizationMember`, `OrganizationSyncReport`,
  `OrganizationSyncResult`, `OrganizationSyncMemberResult` and enum `OrganizationSyncStatus`.
- `ZhylonIdUser::$personalOrgUuid`: uuid of the user's personal organization, stable for
  the life of the user. Store it as `zhylon_org_id`.
- `ZhylonIdUser::$personalOrgSlug`: slug of the personal organization.
- Both are `null` if ZhylonID does not send them yet or sends an invalid value, and are the last
  constructor arguments, so code that builds `ZhylonIdUser` itself keeps working.
- `getSyncUsers()` passes `personal_org_uuid` / `personal_org_slug` per user through as ZhylonID sends them.

## [2.0.0] - 2026-10-25

ZhylonID unavailability is no longer reported as "user does not exist". The package now
decides this consistently for all apps. See [UPGRADE.md](UPGRADE.md).

### Breaking
- `userExists()`, `findUserByEmail()`, `getUser()`, `changeEmail()` and `getSyncUsers()` throw
  `Zhylon\ZhylonIdService\Exceptions\ZhylonIdUnavailableException` on timeout, connection
  error, 401/403, 404, 5xx, a failed token request or an unparseable response (new default
  `on_failure=block`). In 1.x `userExists()` returned `false` in all of these cases.
- `userExists()` no longer calls the legacy `POST /api/internals/check-user`. It uses the new
  JSON:API endpoint `POST /api/internals/users/lookup`: `200` = exists, `404` with code
  `not_found` = does not exist. A 404 without `not_found` (route missing, older ZhylonID)
  counts as a failure. **Requires a ZhylonID release with the lookup endpoint.**
- `userExists()` and `changeEmail()` throw `InvalidArgumentException` for an empty or invalid
  email, before any request is sent.
- `ZhylonIdServiceContract` has new methods `findUserByEmail()`, `getUser()` and `changeEmail()`. Custom
  implementations and test doubles must add them.
- Token request failures throw `ZhylonIdUnavailableException` (a `RuntimeException`
  subclass, so existing `catch (RuntimeException)` blocks still match).
- `zhylon-id:sync-users` no longer links local users to ZhylonID accounts that already exist
  for the same email. They are listed as conflicts and skipped. The command refuses to run
  while `on_failure=allow` is set.
- Default `http_timeout` lowered from 10 s to 5 s.

### Added
- Config `on_failure` (`ZHYLONID_SERVICE_ON_FAILURE`): `block` (default) or `allow`
  (returns the negative result and logs a warning). Unknown values count as `block`.
- Config `connect_timeout` (`ZHYLONID_SERVICE_CONNECT_TIMEOUT`, default 2 s).
- `findUserByEmail(string $email): ?ZhylonIdUser`: like `userExists()`, but returns the user
  with `emailVerified`.
- `getUser(string $zhylonId): ?ZhylonIdUser` with `emailVerified` and `pendingEmailChange`,
  via `GET /api/internals/users/{zhylon_id}`. `null` for an unknown user (JSON:API
  `not_found`). A non-boolean `email_verified` counts as an invalid response, never as verified.
- `changeEmail(string $zhylonId, string $newEmail): EmailChangeResult` with status
  `pending_verification`, `email_taken` or `unavailable` (allow mode only). Talks to
  `PATCH /api/internals/users/{zhylon_id}/email`.
  Requires a ZhylonID release that includes this endpoint.
- Failure reason `rate_limited` (HTTP 429) with `ZhylonIdUnavailableException::$retryAfter`
  from the `Retry-After` header.
- `zhylon-id:sync-users --dry-run`: lists accounts that would be created and conflicts,
  writes nothing.
- Enums `FailureReason`, `OnFailure`, `EmailChangeStatus` and DTOs `EmailChangeResult`,
  `ZhylonIdUser`, `PendingEmailChange`.

### Changed
- A 401 from the internal API removes the cached access token, so the next call fetches a
  fresh one. Token caching itself is unchanged. Failure results are never cached.
- The sync command only links users that ZhylonID reports as created by this request
  (`created: true` in the sync response). `created: false` or a missing flag is never
  linked, which also covers an account created between the check and the push.

### Security
- Failure logs contain only `operation`, `reason` and HTTP `status`. No response bodies,
  secrets, tokens, email addresses or transport error messages.

## [1.0.1] - 2026-08-23

### Fixed
- Service name error.

## [1.0.0] - 2026-08-23

### Added
- Initial extraction from Sitealarm's internal `ZhylonIdService` into a standalone,
  config-driven package.
- `ZhylonIdServiceContract` for DI/testing against an interface (TECH_STACK.md pattern).
- `zhylon-id:sync-users` Artisan command, generalized to any configurable user model.
- `ZhylonId` facade.

### Changed
- Config is fully `env()`-driven; no product-specific defaults (e.g. Sitealarm) baked in.
- OAuth token cache key is namespaced per client id (`sha256`), safe for a shared cache
  across multiple ZhylonID-connected products.
- Failed OAuth token requests no longer include the raw response body in exceptions/logs.
- HTTPS is enforced for the ZhylonID endpoint by default.

### Removed
- The Fortify-specific `RegisterController` was intentionally **not** included — it's
  app-specific glue code, documented instead in the README as an integration recipe.
