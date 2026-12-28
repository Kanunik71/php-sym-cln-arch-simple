<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Outbox;

use App\Application\Enum\Outbox\OutboxTypeEnum;
use App\Application\Event\File\FileDetachedEvent;
use App\Application\Event\File\StoragePurgeEvent;
use App\Application\Event\Task\TaskCreatedEvent;
use App\Application\Event\TaskGroup\TaskGroupRecalculationByGroupIdsRequestedEvent;
use App\Application\Event\TaskGroup\TaskGroupRecalculationByTaskRequestedEvent;
use App\Application\Event\User\UserRegisteredEvent;
use App\Application\Event\User\UserUpdatedEvent;
use App\Infrastructure\Outbox\OutboxPayloadMapper;
use LogicException;
use PHPUnit\Framework\TestCase;
use stdClass;

final class OutboxPayloadMapperTest extends TestCase
{
    private const ACCOUNT_ID = '01900000-0000-7000-8000-000000000001';

    public function testRoundTripsAllContractTypesWithStableContractLiterals(): void
    {
        $mapper = new OutboxPayloadMapper();
        $cases = [
            [
                OutboxTypeEnum::TaskCreated,
                new TaskCreatedEvent(
                    taskId: 'task-1',
                    accountId: self::ACCOUNT_ID,
                    name: 'Write tests',
                    estimateTime: 30,
                    parentId: 'parent-1',
                ),
                '{"taskId":"task-1","accountId":"'.self::ACCOUNT_ID.'","name":"Write tests","estimateTime":30,"parentId":"parent-1"}',
            ],
            [
                OutboxTypeEnum::TaskCreated,
                new TaskCreatedEvent(
                    taskId: 'task-2',
                    accountId: self::ACCOUNT_ID,
                    name: 'Root task',
                    estimateTime: null,
                ),
                '{"taskId":"task-2","accountId":"'.self::ACCOUNT_ID.'","name":"Root task","estimateTime":null,"parentId":null}',
            ],
            [
                OutboxTypeEnum::FileDetached,
                new FileDetachedEvent(fileId: 'file-1'),
                '{"fileId":"file-1"}',
            ],
            [
                OutboxTypeEnum::TaskGroupRecalculationByTaskRequested,
                new TaskGroupRecalculationByTaskRequestedEvent(accountId: self::ACCOUNT_ID, taskId: 'task-3'),
                '{"accountId":"'.self::ACCOUNT_ID.'","taskId":"task-3"}',
            ],
            [
                OutboxTypeEnum::TaskGroupRecalculationByGroupIdsRequested,
                new TaskGroupRecalculationByGroupIdsRequestedEvent(
                    accountId: self::ACCOUNT_ID,
                    taskGroupIds: ['group-2', 'group-1'],
                ),
                '{"accountId":"'.self::ACCOUNT_ID.'","taskGroupIds":["group-1","group-2"]}',
            ],
            [
                OutboxTypeEnum::UserRegistered,
                new UserRegisteredEvent(userId: 'user-1'),
                '{"userId":"user-1","accountId":null}',
            ],
            [
                OutboxTypeEnum::UserRegistered,
                new UserRegisteredEvent(userId: 'user-1', accountId: self::ACCOUNT_ID),
                '{"userId":"user-1","accountId":"'.self::ACCOUNT_ID.'"}',
            ],
            [
                OutboxTypeEnum::UserUpdated,
                new UserUpdatedEvent(userId: 'user-2', accountId: self::ACCOUNT_ID),
                '{"userId":"user-2","accountId":"'.self::ACCOUNT_ID.'"}',
            ],
            [
                OutboxTypeEnum::StoragePurge,
                new StoragePurgeEvent(storageKey: 'files/123'),
                '{"storageKey":"files\/123"}',
            ],
        ];

        foreach ($cases as [$type, $payloadObject, $expectedPayload]) {
            $payload = $mapper->encode($type, $payloadObject);
            self::assertSame($expectedPayload, $payload);
            self::assertStringNotContainsString('App\\', $payload, 'Payload must not contain PHP class names.');

            self::assertEquals($payloadObject, $mapper->decode($type, $payload));
        }
    }

    public function testFileDetachedPayloadHasNoAccountId(): void
    {
        $mapper = new OutboxPayloadMapper();

        $payload = $mapper->encode(OutboxTypeEnum::FileDetached, new FileDetachedEvent(fileId: 'file-1'));

        self::assertSame('{"fileId":"file-1"}', $payload);
        self::assertStringNotContainsString('accountId', $payload);
    }

    public function testEncodesPayloadFieldsExplicitly(): void
    {
        $mapper = new OutboxPayloadMapper();

        $payload = $mapper->encode(
            OutboxTypeEnum::TaskCreated,
            new TaskCreatedEvent(
                taskId: 'task-1',
                accountId: self::ACCOUNT_ID,
                name: 'Write tests',
                estimateTime: 30,
                parentId: 'parent-1',
            ),
        );

        self::assertSame(
            '{"taskId":"task-1","accountId":"'.self::ACCOUNT_ID.'","name":"Write tests","estimateTime":30,"parentId":"parent-1"}',
            $payload,
        );
    }

    public function testRejectsPayloadThatDoesNotMatchType(): void
    {
        $mapper = new OutboxPayloadMapper();

        $this->expectException(LogicException::class);
        $mapper->encode(
            OutboxTypeEnum::UserUpdated,
            new TaskCreatedEvent('task-1', self::ACCOUNT_ID, 'Task', null),
        );
    }

    public function testRejectsStoragePurgePayloadForAnotherType(): void
    {
        $mapper = new OutboxPayloadMapper();

        $this->expectException(LogicException::class);
        $mapper->encode(OutboxTypeEnum::UserUpdated, new StoragePurgeEvent('files/1'));
    }

    public function testRejectsUnknownPayloadObject(): void
    {
        $mapper = new OutboxPayloadMapper();

        $this->expectException(LogicException::class);
        $mapper->encode(OutboxTypeEnum::UserUpdated, new stdClass());
    }

    public function testRejectsMalformedPayload(): void
    {
        $mapper = new OutboxPayloadMapper();

        $this->expectException(LogicException::class);
        $mapper->decode(OutboxTypeEnum::UserUpdated, '{broken');
    }

    public function testRejectsPayloadThatIsNotAnObject(): void
    {
        $mapper = new OutboxPayloadMapper();

        $this->expectException(LogicException::class);
        $mapper->decode(OutboxTypeEnum::UserUpdated, '["user-1"]');
    }

    public function testRejectsPayloadWithMissingOrInvalidField(): void
    {
        $mapper = new OutboxPayloadMapper();

        $this->expectException(LogicException::class);
        $mapper->decode(
            OutboxTypeEnum::TaskCreated,
            '{"taskId":"task-1","accountId":"'.self::ACCOUNT_ID.'","name":"n","estimateTime":"30"}',
        );
    }

    public function testRejectsTaskCreatedPayloadWithoutAccountId(): void
    {
        $mapper = new OutboxPayloadMapper();

        $this->expectException(LogicException::class);
        $mapper->decode(
            OutboxTypeEnum::TaskCreated,
            '{"taskId":"task-1","name":"n","estimateTime":30}',
        );
    }

    public function testRejectsUserUpdatedPayloadWithoutAccountId(): void
    {
        $mapper = new OutboxPayloadMapper();

        $this->expectException(LogicException::class);
        $mapper->decode(OutboxTypeEnum::UserUpdated, '{"userId":"user-1"}');
    }

    public function testRejectsPayloadWithInvalidList(): void
    {
        $mapper = new OutboxPayloadMapper();

        $this->expectException(LogicException::class);
        $mapper->decode(
            OutboxTypeEnum::TaskGroupRecalculationByGroupIdsRequested,
            '{"accountId":"'.self::ACCOUNT_ID.'","taskGroupIds":{"0":"group-1"}}',
        );
    }
}
