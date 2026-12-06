<?php

namespace Zhylon\ZhylonIdService\Enums;

/**
 * meta.status of POST /api/internals/users/{zhylon_id}/email-verification.
 */
enum VerificationReportStatus: string
{
    // The address was unverified in ZhylonID and is now verified.
    case Verified = 'verified';

    // It was verified already; nothing changed.
    case AlreadyVerified = 'already_verified';

    // The user had been removed for staying unverified and was restored by this report.
    case Restored = 'restored';
}
