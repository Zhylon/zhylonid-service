<?php

return [

    // Base URL of the ZhylonID instance, e.g. https://id.zhylon.net
    'endpoint' => env('ZHYLONID_SERVICE_ENDPOINT'),

    // OAuth2 client credentials grant — issued per consuming product in ZhylonID.
    // NEVER commit real values. Set these in the consuming app's .env only.
    'client_id' => env('ZHYLONID_SERVICE_CLIENT_ID'),
    'client_secret' => env('ZHYLONID_SERVICE_CLIENT_SECRET'),

    'scope' => env('ZHYLONID_SERVICE_SCOPE', 'internal.read internal.write'),

    // Refuse plaintext HTTP by default. Only disable for local dev against
    // a self-signed / http-only ZhylonID instance.
    'require_https' => env('ZHYLONID_SERVICE_REQUIRE_HTTPS', true),

    'user_agent' => env('ZHYLONID_SERVICE_USER_AGENT', config('app.name').'/1.0'),

    // What happens when ZhylonID is unreachable or answers with an error:
    // "block" (default) throws ZhylonIdUnavailableException, so registrations and
    // email changes stop. "allow" returns the negative result
    // (e.g. userExists() === false) and logs a warning. Only set "allow" on purpose.
    // Any other value is treated as "block".
    'on_failure' => env('ZHYLONID_SERVICE_ON_FAILURE', 'block'),

    // Seconds. Kept short: these calls sit in the user's registration request.
    'http_timeout'    => (int) env('ZHYLONID_SERVICE_HTTP_TIMEOUT', 5),
    'connect_timeout' => (int) env('ZHYLONID_SERVICE_CONNECT_TIMEOUT', 2),

    // Slightly under 3600s so the token is refreshed before Passport expires it.
    'token_cache_ttl' => env('ZHYLONID_SERVICE_TOKEN_TTL', 3500),

    'sync' => [
        // Eloquent model class used by `zhylon-id:sync-users`.
        'user_model' => env('ZHYLONID_SERVICE_USER_MODEL', \App\Models\User::class),

        // Column on that model holding the remote ZhylonID user id.
        'id_column' => env('ZHYLONID_SERVICE_ID_COLUMN', 'zhylon_id'),

        // Provider slug reported to ZhylonID (defaults to app name).
        'provider' => env('ZHYLONID_SERVICE_PROVIDER', config('app.name')),

        // Optional columns `zhylon-id:sync-users` fills from ZhylonID, null = off.
        // When set, the command also refreshes them for users that already have a zhylon_id.
        // org_column: uuid of the user's personal organization (e.g. zhylon_org_id).
        // activated_column: boolean, whether the user is activated in ZhylonID (e.g. zhylon_activated).
        'org_column'       => env('ZHYLONID_SERVICE_ORG_COLUMN'),
        'activated_column' => env('ZHYLONID_SERVICE_ACTIVATED_COLUMN'),
    ],

    // `zhylon-id:push-verifications`: reports emails verified in the app to ZhylonID.
    'verification' => [
        // Column that is set when the user verified the email in the app.
        'verified_column' => env('ZHYLONID_SERVICE_VERIFIED_COLUMN', 'email_verified_at'),

        // Nullable timestamp column the command sets after a successful report
        // (e.g. zhylon_verification_reported_at). Required for the command; null = not set up.
        'reported_column' => env('ZHYLONID_SERVICE_REPORTED_COLUMN'),
    ],

];
