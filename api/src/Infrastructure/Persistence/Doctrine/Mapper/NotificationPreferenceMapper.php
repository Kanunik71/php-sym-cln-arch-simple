<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Mapper;

use App\Application\Enum\Notification\NotificationChannelEnum;
use App\Application\Enum\Notification\NotificationTypeEnum;
use App\Application\Model\Notification\NotificationPreferenceModel;
use App\Application\Model\Notification\NotificationPreferencesModel;
use App\Infrastructure\Persistence\Doctrine\Entity\UserEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\UserNotificationPreferencesEntity;
use App\Infrastructure\Persistence\Doctrine\EntityReferenceAdapter;
use App\Shared\Utils\UidUtils;
use LogicException;
use stdClass;
use Symfony\Component\Uid\Uuid;

final class NotificationPreferenceMapper
{
    public function __construct(
        private readonly EntityReferenceAdapter $entityReference,
    ) {
    }

    public function toModel(UserNotificationPreferencesEntity $entity): NotificationPreferencesModel
    {
        return new NotificationPreferencesModel(
            id: UidUtils::toString($entity->getId()),
            ownerId: UidUtils::toString($entity->getUserId()),
            accountId: UidUtils::toString($entity->getAccountId()),
            preferences: $this->decodePreferences($entity->getPreferences()),
            createdAt: $entity->getCreatedAt(),
            updatedAt: $entity->getUpdatedAt(),
        );
    }

    public function toEntity(
        NotificationPreferencesModel $preferences,
        ?UserNotificationPreferencesEntity $entity = null,
    ): UserNotificationPreferencesEntity {
        $entity ??= new UserNotificationPreferencesEntity();
        $entity->setId(Uuid::fromString($preferences->id));

        /** @var UserEntity $user */
        $user = $this->entityReference->getReference(
            UserEntity::class,
            Uuid::fromString($preferences->ownerId),
        );

        $encoded = [];

        foreach ($preferences->preferences as $preference) {
            $encoded[$preference->type->value] = $this->encodePreference($preference);
        }

        $entity
            ->setUser($user)
            ->setAccountId(Uuid::fromString($preferences->accountId))
            ->setPreferences($encoded)
            ->setCreatedAt($preferences->createdAt)
            ->setUpdatedAt($preferences->updatedAt);

        return $entity;
    }

    /**
     * Serializes typed preferences as a JSON object (`{}` for an empty map).
     *
     * @param list<NotificationPreferenceModel> $preferences
     */
    public function toStorageJson(array $preferences): string
    {
        $map = [];

        foreach ($preferences as $preference) {
            $map[$preference->type->value] = $this->encodePreference($preference);
        }

        return json_encode($map === [] ? new stdClass() : $map, JSON_THROW_ON_ERROR);
    }

    /**
     * @return array<string, NotificationPreferenceModel>
     */
    private function decodePreferences(mixed $raw): array
    {
        if (!is_array($raw)) {
            throw new LogicException('Notification preferences snapshot must be a JSON object.');
        }

        if ($raw === []) {
            return [];
        }

        if (array_is_list($raw)) {
            throw new LogicException('Notification preferences snapshot must be a JSON object.');
        }

        $preferences = [];

        foreach ($raw as $typeValue => $data) {
            if (!is_string($typeValue)) {
                throw new LogicException('Notification preferences snapshot keys must be notification types.');
            }

            $type = NotificationTypeEnum::tryFrom($typeValue);

            if ($type === null || $type->isTransactional()) {
                continue;
            }

            if (!is_array($data) || array_is_list($data)) {
                throw new LogicException(sprintf('Notification preference "%s" must be an object.', $typeValue));
            }

            $enabled = $data['enabled'] ?? null;
            $rawChannels = $data['channels'] ?? null;

            if (!is_bool($enabled) || !is_array($rawChannels) || !array_is_list($rawChannels)) {
                throw new LogicException(sprintf('Notification preference "%s" has an invalid shape.', $typeValue));
            }

            $channels = [];

            foreach ($rawChannels as $rawChannel) {
                $channel = is_string($rawChannel) ? NotificationChannelEnum::tryFrom($rawChannel) : null;

                if ($channel === null) {
                    throw new LogicException(sprintf('Notification preference "%s" has an unknown channel.', $typeValue));
                }

                $channels[] = $channel;
            }

            $preferences[$type->value] = new NotificationPreferenceModel(
                type: $type,
                enabled: $enabled,
                channels: $channels,
            );
        }

        return $preferences;
    }

    /** @return array{enabled: bool, channels: list<string>} */
    private function encodePreference(NotificationPreferenceModel $preference): array
    {
        return [
            'enabled' => $preference->enabled,
            'channels' => array_map(
                static fn (NotificationChannelEnum $channel): string => $channel->value,
                $preference->channels,
            ),
        ];
    }
}
