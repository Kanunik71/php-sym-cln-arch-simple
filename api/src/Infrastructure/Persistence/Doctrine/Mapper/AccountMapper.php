<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine\Mapper;

use App\Application\Enum\Account\AccountRoleEnum;
use App\Application\Mapper\Account\AccountViewModelMapper;
use App\Application\Model\Account\AccountMemberModel;
use App\Application\Model\Account\AccountModel;
use App\Application\Model\Account\Read\AccountViewModel;
use App\Application\ValueObject\Account\AccountNameVo;
use App\Infrastructure\Persistence\Doctrine\Entity\AccountEntity;
use App\Infrastructure\Persistence\Doctrine\Entity\AccountUserEntity;
use App\Shared\Utils\UidUtils;
use Symfony\Component\Uid\Uuid;

final class AccountMapper
{
    public function toModel(AccountEntity $entity): AccountModel
    {
        return new AccountModel(
            id: UidUtils::toString($entity->getId()),
            name: AccountNameVo::fromStorage($entity->getName())->toString(),
            ownerId: UidUtils::toString($entity->getOwnerId()),
            createdAt: $entity->getCreatedAt(),
            updatedAt: $entity->getUpdatedAt(),
        );
    }

    public function toViewModel(AccountEntity $entity, AccountRoleEnum $role): AccountViewModel
    {
        return AccountViewModelMapper::fromModel($this->toModel($entity), $role);
    }

    public function toEntity(AccountModel $account, ?AccountEntity $entity = null): AccountEntity
    {
        $entity ??= new AccountEntity();
        $entity
            ->setId(Uuid::fromString($account->id))
            ->setName($account->name)
            ->setOwnerId(Uuid::fromString($account->ownerId))
            ->setCreatedAt($account->createdAt)
            ->setUpdatedAt($account->updatedAt);

        return $entity;
    }

    public function toMemberModel(AccountUserEntity $entity): AccountMemberModel
    {
        return new AccountMemberModel(
            id: UidUtils::toString($entity->getId()),
            accountId: UidUtils::toString($entity->getAccountId()),
            userId: UidUtils::toString($entity->getUserId()),
            role: $entity->getRole(),
            createdAt: $entity->getCreatedAt(),
        );
    }

    public function toMemberEntity(AccountMemberModel $member, ?AccountUserEntity $entity = null): AccountUserEntity
    {
        $entity ??= new AccountUserEntity();
        $entity
            ->setId(Uuid::fromString($member->id))
            ->setAccountId(Uuid::fromString($member->accountId))
            ->setUserId(Uuid::fromString($member->userId))
            ->setRole($member->role)
            ->setCreatedAt($member->createdAt);

        return $entity;
    }
}
