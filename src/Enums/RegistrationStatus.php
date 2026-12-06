<?php

namespace Zhylon\ZhylonIdService\Enums;

/**
 * meta.status of POST /api/internals/users.
 */
enum RegistrationStatus: string
{
    // ZhylonID created a new user (email unverified, not activated). Create the local user with its id.
    case Created = 'created';

    // A user with this email exists but was never activated (created by an app, no own ZhylonID
    // password). Create the local user with its id and send your own verification mail.
    case Existing = 'existing';

    // A user with this email exists and is activated. No user data: do not register locally,
    // send the user to the ZhylonID login (OAuth with login_hint).
    case RequiresLogin = 'requires_login';
}
