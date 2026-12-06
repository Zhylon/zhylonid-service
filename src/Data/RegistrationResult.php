<?php

namespace Zhylon\ZhylonIdService\Data;

use Zhylon\ZhylonIdService\Enums\RegistrationStatus;

/**
 * Outcome of ZhylonIdRegistrationContract::registerUser().
 *
 * $user is set for Created and Existing, and null only for RequiresLogin. For Created and
 * Existing, store $user->id as zhylon_id (and $user->personalOrgUuid as zhylon_org_id) on the
 * local user. For RequiresLogin, do not register locally: send the user to the ZhylonID login.
 */
final readonly class RegistrationResult
{
    public function __construct(
        public RegistrationStatus $status,
        public bool $created,
        public ?ZhylonIdUser $user,
    ) {}

    public function hasUser(): bool
    {
        return RegistrationStatus::RequiresLogin !== $this->status && null !== $this->user;
    }

    public function requiresLogin(): bool
    {
        return RegistrationStatus::RequiresLogin === $this->status;
    }
}
