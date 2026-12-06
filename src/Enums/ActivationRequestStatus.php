<?php

namespace Zhylon\ZhylonIdService\Enums;

/**
 * Outcome of POST /api/internals/users/{zhylon_id}/activation.
 */
enum ActivationRequestStatus: string
{
    // ZhylonID sent the activation link (or had sent one a moment ago). Tell the user to check the inbox.
    case Sent = 'activation_sent';

    // The user is already activated. Send them to the ZhylonID login instead.
    case AlreadyActivated = 'already_activated';
}
