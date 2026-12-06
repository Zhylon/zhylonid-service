<?php

namespace Zhylon\ZhylonIdService\Contracts;

use Zhylon\ZhylonIdService\Data\RegistrationResult;
use Zhylon\ZhylonIdService\Enums\ActivationRequestStatus;
use Zhylon\ZhylonIdService\Enums\VerificationReportStatus;
use Zhylon\ZhylonIdService\Exceptions\EmailUnavailableException;
use Zhylon\ZhylonIdService\Exceptions\ZhylonIdUnavailableException;
use Zhylon\ZhylonIdService\Exceptions\ZhylonIdUserDeletedException;

/**
 * Registration in apps with their own sign-up form: the app creates the ZhylonID user in the
 * same step as its local user, reports email verifications done in the app, and lets ZhylonID
 * send the activation link.
 *
 * A separate interface, so existing implementations and test doubles of
 * ZhylonIdServiceContract keep working.
 *
 * These methods ignore zhylonid-service.on_failure and always throw
 * ZhylonIdUnavailableException when ZhylonID gives no trustworthy answer: a registration must
 * not continue without ZhylonID, and a missed report or activation must be retried.
 */
interface ZhylonIdRegistrationContract
{
    /**
     * POST /api/internals/users (scope internal.write). No password is sent; it stays in the app.
     *
     * Created / Existing: create the local user with $result->user->id as zhylon_id.
     * RequiresLogin: an activated account exists; send the user to the ZhylonID login.
     *
     * @throws EmailUnavailableException The address belongs to a deleted account.
     * @throws ZhylonIdUnavailableException ZhylonID gave no trustworthy answer.
     * @throws \InvalidArgumentException Empty name, invalid email, or ZhylonID rejected the input (422).
     */
    public function registerUser(string $name, string $email): RegistrationResult;

    /**
     * POST /api/internals/users/{zhylon_id}/email-verification (scope internal.write).
     *
     * Call it after the owner verified the address in the app (verification with the local
     * password, or a password reset). Idempotent.
     *
     * @throws ZhylonIdUserDeletedException The user was deleted in ZhylonID.
     * @throws ZhylonIdUnavailableException ZhylonID gave no trustworthy answer; keep the local state and retry later.
     * @throws \InvalidArgumentException The zhylon id is empty.
     *
     * @return VerificationReportStatus|null Null for an unknown user.
     */
    public function markEmailVerified(string $zhylonId): ?VerificationReportStatus;

    /**
     * POST /api/internals/users/{zhylon_id}/activation (scope internal.write).
     *
     * ZhylonID mails the user a link to choose a ZhylonID password. Repeated calls within a
     * short time send no second mail but still answer Sent.
     *
     * @throws ZhylonIdUnavailableException ZhylonID gave no trustworthy answer (429: see $retryAfter).
     * @throws \InvalidArgumentException The zhylon id is empty.
     *
     * @return ActivationRequestStatus|null Null for an unknown user.
     */
    public function requestActivation(string $zhylonId): ?ActivationRequestStatus;
}
