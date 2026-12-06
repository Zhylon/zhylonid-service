<?php

namespace Zhylon\ZhylonIdService\Exceptions;

use RuntimeException;

/**
 * The ZhylonID user was deleted and cannot be changed any more.
 *
 * ZhylonID answers HTTP 410 with code `user_deleted`. Thrown regardless of on_failure.
 */
final class ZhylonIdUserDeletedException extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('The ZhylonID user was deleted.');
    }

    public function errorCode(): string
    {
        return 'user_deleted';
    }
}
