<?php

namespace Zhylon\ZhylonIdService\Exceptions;

use RuntimeException;

/**
 * ZhylonID cannot use this email for a new account right now (it still belongs to a deleted
 * account). Show a neutral message; do not register locally.
 *
 * ZhylonID answers HTTP 409 with code `email_unavailable`. Thrown regardless of on_failure.
 */
final class EmailUnavailableException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('ZhylonID cannot use this email address for a new account.');
    }

    public function errorCode(): string
    {
        return 'email_unavailable';
    }
}
