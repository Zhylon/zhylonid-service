# Upgrade Guide

## 2.2 → 2.3

No breaking changes. Existing calls, return types and test doubles keep working.

```bash
composer require zhylon/zhylonid-service:^2.3
```

**Order:** deploy a ZhylonID release with `POST /api/internals/users`,
`POST /api/internals/users/{zhylon_id}/email-verification`,
`POST /api/internals/users/{zhylon_id}/activation` and the `activated` field first. Against an
older ZhylonID the new methods fail with `unexpected_status` (404) and `activated` is `null`.

### Checklist for apps with their own registration form

- [ ] **Registration:** call `registerUser($name, $email)` in the same step as the local user,
      instead of `userExists()` + `getSyncUsers()`. Handle all three statuses: `Created` and
      `Existing` → create the local user with `zhylon_id` (and `zhylon_org_id`); `RequiresLogin` →
      no local user, redirect to the ZhylonID login with `login_hint`. Catch
      `ZhylonIdUnavailableException` and `EmailUnavailableException` and stop the registration.
      `registerUser()` ignores `on_failure=allow` on purpose.
- [ ] **Login:** look the user up (`findUserByEmail()`) before checking the local password. If
      `activated` is `true`, redirect to the ZhylonID login and skip the local password. Store the
      state locally (e.g. `zhylon_activated`) as fallback for outages.
- [ ] **Verification:** after the owner verified the address in the app, call
      `markEmailVerified($user->zhylon_id)`.
- [ ] **Nightly push:** add a nullable `zhylon_verification_reported_at` column, set
      `ZHYLONID_SERVICE_REPORTED_COLUMN=zhylon_verification_reported_at` and schedule
      `zhylon-id:push-verifications` daily. Run it once by hand after the upgrade, so all
      verifications from before reach ZhylonID: ZhylonID may remove users that stay unverified.
- [ ] **Activation (optional):** offer "Activate your ZhylonID account" for users that are not
      activated, via `requestActivation($user->zhylon_id)`.
- [ ] **Sync columns (optional):** set `ZHYLONID_SERVICE_ORG_COLUMN` and/or
      `ZHYLONID_SERVICE_ACTIVATED_COLUMN`; `zhylon-id:sync-users` then also fills them for existing
      users. Both are off by default.

## 1.x → 2.0

v2 stops apps from quietly registering users or changing emails while ZhylonID is
unreachable. The package now decides this for every app. Default: **block**.

```bash
composer require zhylon/zhylonid-service:^2.0
```

**Order:** deploy a ZhylonID release with `POST /api/internals/users/lookup`,
`GET /api/internals/users/{zhylon_id}` and `PATCH /api/internals/users/{zhylon_id}/email`
first. Against an older ZhylonID, v2 blocks every registration (`unexpected_status`, 404).

### Checklist for every app (Sitealarm, Zhylon Captcha, Zhylon Realtime)

#### 1. Registration: catch `ZhylonIdUnavailableException`

`userExists()` used to return `false` on any error, and the app then created a local user.
Now it throws.

```php
use Zhylon\ZhylonIdService\Exceptions\ZhylonIdUnavailableException;

try {
    $exists = $zhylonId->userExists($email);
} catch (ZhylonIdUnavailableException $e) {
    // Show "Registration is not possible right now, please try again in a few minutes."
    // No local fallback. Optionally report($e) — the message contains no secrets or bodies.
    return back()->withInput()->withErrors(['email' => __('auth.registration_unavailable')]);
}
```

- [ ] Wrap every `userExists()` call (registration controller, Fortify `CreateNewUser`,
      API registration endpoints).
- [ ] Add the "registration currently not possible" message (and translations).
- [ ] Do not catch the exception just to continue the registration anyway.
- [ ] `userExists()` now throws `InvalidArgumentException` for an empty or invalid email:
      validate the request first (`'email' => ['required', 'email']`).

#### 2. Email changes only via `changeEmail()`

- [ ] Remove every code path that writes a new `email` for a user with a `zhylon_id`
      (profile form, Fortify `UpdateUserProfileInformation`, admin panels, API).
- [ ] Call `changeEmail($user->zhylon_id, $newEmail)` instead, and handle the result:
  - `PendingVerification` → show "We sent a confirmation link to your new address."
  - `EmailTaken` → validation error "This email address is already in use."
  - `ZhylonIdUnavailableException` (block mode) → "Email changes are not possible right now."
- [ ] **Do not change the local email** at that point. ZhylonID swaps it only after
      confirmation. The app picks up the new address from ZhylonID later (e.g. on the next
      login via zhylon-auth).
- [ ] A 429 throws `ZhylonIdUnavailableException` with reason `rate_limited`: show
      "Too many attempts, please try again later" (`$e->retryAfter` has the seconds).
- [ ] Requires a ZhylonID release with `PATCH /api/internals/users/{zhylon_id}/email`
      Against an older ZhylonID, `changeEmail()` fails with
      `unexpected_status` (404). Deploy ZhylonID first, then the apps.

#### 3. Read-only email for users with a `zhylon_id`

- [ ] UI: render the email field as read-only/disabled when `zhylon_id` is set, with a
      "Change email" action that goes through `changeEmail()`.
- [ ] Server side: reject or ignore an `email` input for these users in validation or the
      update action. The disabled field alone is not enough.

#### 4. Configuration

- [ ] Leave `ZHYLONID_SERVICE_ON_FAILURE` unset (= `block`). Use `allow` only with a
      documented reason. It brings back the 1.x behaviour plus a warning log.
- [ ] Check the new timeout defaults: `ZHYLONID_SERVICE_HTTP_TIMEOUT=5` (was 10) and
      `ZHYLONID_SERVICE_CONNECT_TIMEOUT=2`.
- [ ] Re-publish or compare a published `config/zhylonid-service.php`
      (`on_failure`, `connect_timeout` are new).

#### 5. Sync command

- [ ] Run `php artisan zhylon-id:sync-users --dry-run` first and review the conflicts.
- [ ] Conflicts (email already exists in ZhylonID) are no longer linked automatically. They
      stay without `zhylon_id` until the account-linking flow (zhylon-auth v3.0) exists.
- [ ] The command refuses to run while `on_failure=allow` is set.

#### 6. Tests and custom implementations

- [ ] Fakes or custom classes implementing `ZhylonIdServiceContract` must add
      `findUserByEmail(string $email): ?ZhylonIdUser`,
      `getUser(string $zhylonId): ?ZhylonIdUser` and
      `changeEmail(string $zhylonId, string $newEmail): EmailChangeResult`.
- [ ] Tests that relied on `userExists()` returning `false` for HTTP errors must expect
      `ZhylonIdUnavailableException` instead.
- [ ] `Http::fake` for `api/internals/check-user` no longer applies. Fake
      `POST api/internals/users/lookup` instead: `200` with a JSON:API `users` resource
      (exists) or `404 {"errors":[{"code":"not_found"}]}` (does not exist).

### Behaviour reference

| Situation                             | 1.x `userExists()` | 2.0 `block` (default)                  | 2.0 `allow`       |
|---------------------------------------|--------------------|----------------------------------------|-------------------|
| Account exists (1.x: check-user `failed`, 2.0: lookup `200`) | `true` | `true`         | `true`            |
| No account (1.x: check-user `ok`, 2.0: lookup `404 not_found`) | `false` | `false`      | `false`           |
| Timeout / connection error            | `false`            | exception (`timeout` / `connection_failed`) | `false` + warning |
| 401 / 403                             | `false`            | exception (`unauthorized`)             | `false` + warning |
| 404 without `not_found` (route missing) | `false`          | exception (`unexpected_status`)        | `false` + warning |
| 5xx                                   | `false`            | exception (`server_error`)             | `false` + warning |
| Token request failed                  | `false`            | exception (`token_request_failed`)     | `false` + warning |
| Broken JSON / no `users` resource     | `true`             | exception (`invalid_response`)         | `false` + warning |
| Empty / invalid email                 | `false`            | `InvalidArgumentException`             | `InvalidArgumentException` |
