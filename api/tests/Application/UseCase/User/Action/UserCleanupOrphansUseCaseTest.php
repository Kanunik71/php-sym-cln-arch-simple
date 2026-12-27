<?php

declare(strict_types=1);

namespace App\Tests\Application\UseCase\User\Action;

use App\Application\UseCase\User\Action\UserCleanupOrphansUseCase;
use App\Shared\Utils\UidUtils;
use App\Tests\DatabaseTestCase;
use App\Tests\Support\Trait\Common\DatabaseRawSqlTrait;

final class UserCleanupOrphansUseCaseTest extends DatabaseTestCase
{
    use DatabaseRawSqlTrait;

    public function testClearsOrphanAvatarAndDeletesOrphanRefreshTokens(): void
    {
        $owner = $this->bed->seedDefaultUser();
        $missingId = UidUtils::generateString();

        $this->rawExec(
            'UPDATE users SET avatar_file_id = CAST(:missing AS uuid) WHERE id = CAST(:id AS uuid)',
            ['missing' => $missingId, 'id' => $owner->getId()],
        );
        $this->rawExec(
            'INSERT INTO refresh_tokens (id, user_id, token_hash, family_id, created_at, expires_at, revoked_at) VALUES (CAST(:id AS uuid), CAST(:userId AS uuid), :hash, CAST(:familyId AS uuid), NOW(), NOW() + INTERVAL \'1 day\', NULL)',
            [
                'id' => UidUtils::generateString(),
                'userId' => $missingId,
                'hash' => hash('sha256', UidUtils::generateString()),
                'familyId' => UidUtils::generateString(),
            ],
        );

        $this->bed->clear();

        $useCase = $this->bed->get(UserCleanupOrphansUseCase::class);
        self::assertSame(2, $useCase->execute());
        $this->bed->clear();

        $ownerAfter = $this->bed->findUserById($owner->getId());
        self::assertNotNull($ownerAfter);
        self::assertNull($ownerAfter->avatarFileId);
        self::assertSame(0, $this->rawCount(
            'SELECT COUNT(*) FROM refresh_tokens WHERE user_id = CAST(:id AS uuid)',
            ['id' => $missingId],
        ));
        self::assertSame(0, $useCase->execute());
    }
}
