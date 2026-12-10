<?php

declare(strict_types=1);

namespace App\Application\Exception;

use DomainException;
use Throwable;

/**
 * A use-case exception: `codeId` names the domain failure, `role` names the
 * nature of the refusal. Factories are the only way to build one (the constructor
 * is protected), so every instance carries a role.
 */
abstract class CodedException extends DomainException implements CodedExceptionInterface
{
    protected function __construct(
        string $message,
        private readonly FailureRoleEnum $role,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    public function getRole(): FailureRoleEnum
    {
        return $this->role;
    }
}
