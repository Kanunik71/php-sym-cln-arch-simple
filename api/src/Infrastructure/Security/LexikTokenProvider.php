<?php

declare(strict_types=1);

namespace App\Infrastructure\Security;

use App\Application\Port\Security\TokenProviderInterface;
use App\Shared\Utils\UidUtils;
use Lexik\Bundle\JWTAuthenticationBundle\Services\JWTTokenManagerInterface;

final readonly class LexikTokenProvider implements TokenProviderInterface
{
    public function __construct(
        private JWTTokenManagerInterface $jwtManager,
    ) {
    }

    public function generateToken(string $userId, string $email, ?string $accountId): string
    {
        $canonicalAccountId = $accountId !== null ? UidUtils::canonicalString($accountId) : null;
        $user = new SecurityUser($userId, $email, $canonicalAccountId);

        return $this->jwtManager->createFromPayload($user, [
            'email' => $email,
            'accountId' => $canonicalAccountId,
        ]);
    }
}
