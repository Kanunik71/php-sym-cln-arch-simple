<?php

declare(strict_types=1);

namespace App\Tests\Presentation\Console\Auth;

use App\Application\Model\Auth\RefreshTokenModel;
use App\Application\Port\Auth\RefreshTokenRepositoryInterface;
use App\Application\Service\Auth\RefreshTokenService;
use App\Application\UseCase\User\Action\UserRefreshTokenCleanupUseCase;
use App\Presentation\Console\Auth\CleanupRefreshTokensConsole;
use App\Shared\Utils\UidUtils;
use App\Tests\DatabaseTestCase;
use DateTimeImmutable;
use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use Symfony\Component\Console\Tester\CommandTester;

final class CleanupRefreshTokensConsoleTest extends DatabaseTestCase
{
    public function testLogsSummaryOnlyWhenTokensWereDeleted(): void
    {
        $user = $this->bed->createUser(email: 'refresh-cleanup-console@example.com');
        $repository = $this->bed->get(RefreshTokenRepositoryInterface::class);
        $this->bed->run(fn () => $repository->save(RefreshTokenModel::create(
            userId: $user->getId(),
            tokenHash: RefreshTokenService::hash('rt_'.UidUtils::generateString()),
            familyId: UidUtils::generateString(),
            expiresAt: new DateTimeImmutable('-8 days'),
        )));

        $handler = new TestHandler();
        $command = new CleanupRefreshTokensConsole(
            $this->bed->get(UserRefreshTokenCleanupUseCase::class),
            new Logger('command', [$handler]),
        );
        $tester = new CommandTester($command);

        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('Deleted 1 refresh token(s).', $tester->getDisplay());

        $records = $handler->getRecords();
        self::assertCount(1, $records);
        self::assertSame(Level::Info, $records[0]->level);
        self::assertSame('Refresh tokens cleanup finished.', $records[0]->message);
        self::assertSame('app:auth:cleanup-refresh-tokens', $records[0]->context['command']);
        self::assertSame(1, $records[0]->context['deleted']);

        $handler->clear();
        self::assertSame(0, $tester->execute([]));
        self::assertStringContainsString('Deleted 0 refresh token(s).', $tester->getDisplay());
        self::assertSame([], $handler->getRecords());
    }
}
