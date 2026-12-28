<?php

declare(strict_types=1);

namespace App\Application\Port\Security;

interface AccountAwareUserInterface
{
    public function getAccountId(): ?string;
}
