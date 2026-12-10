<?php

declare(strict_types=1);

namespace App\Application\Exception;

interface CodedExceptionInterface
{
    public function getCodeId(): ErrorCodeEnum;

    public function getRole(): FailureRoleEnum;
}
