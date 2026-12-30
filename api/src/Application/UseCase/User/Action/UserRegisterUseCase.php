<?php

declare(strict_types=1);

namespace App\Application\UseCase\User\Action;

use App\Application\Enum\Account\AccountRoleEnum;
use App\Application\Exception\User\UserAlreadyExistsException;
use App\Application\Exception\ValidationException;
use App\Application\Mapper\User\UserRegisterModelMapper;
use App\Application\Model\Account\AccountMemberModel;
use App\Application\Model\Account\AccountModel;
use App\Application\Model\User\Action\UserRegisterModel;
use App\Application\Model\User\Read\UserRegisterSuccessModel;
use App\Application\Model\User\UserModel;
use App\Application\Policy\User\PasswordPolicy;
use App\Application\Policy\User\RegisterUserPolicy;
use App\Application\Port\Account\AccountRepositoryInterface;
use App\Application\Port\Security\PasswordHasherInterface;
use App\Application\Port\Transaction\TransactionManagerInterface;
use App\Application\Port\User\UserRepositoryInterface;
use App\Application\Service\Notification\Lifecycle\NotificationPreferenceLifecycleService;
use App\Application\Service\User\Lifecycle\UserLifecycleService;

final readonly class UserRegisterUseCase
{
    public function __construct(
        private RegisterUserPolicy $registerUserPolicy,
        private PasswordPolicy $passwordPolicy,
        private UserRepositoryInterface $userRepository,
        private AccountRepositoryInterface $accountRepository,
        private PasswordHasherInterface $passwordHasher,
        private UserLifecycleService $userLifecycleService,
        private NotificationPreferenceLifecycleService $notificationPreferenceLifecycleService,
        private TransactionManagerInterface $transactionManager,
    ) {
    }

    public function execute(UserRegisterModel $model): UserRegisterSuccessModel
    {
        if (!$this->registerUserPolicy->canRegister($this->userRepository->existsByEmail($model->email))) {
            throw UserAlreadyExistsException::withEmail($model->email->toString());
        }

        $passwordError = $this->passwordPolicy->validate($model->password);
        if ($passwordError !== null) {
            throw new ValidationException($passwordError);
        }

        $user = UserModel::create(
            email: $model->email,
            passwordHash: $this->passwordHasher->hash($model->password),
            fname: $model->fname,
            lname: $model->lname,
            city: $model->location?->city,
            phone: $model->phone,
        );

        $account = $model->accountName !== null
            ? AccountModel::create($model->accountName->toString(), $user->id)
            : null;
        $user = $user->withLastAccountId($account?->id);

        $savedUser = $this->transactionManager->run(
            function () use ($user, $account): UserModel {
                $saved = $this->userRepository->save($user);

                if ($account !== null) {
                    $savedAccount = $this->accountRepository->save($account);
                    $this->accountRepository->addMember(
                        AccountMemberModel::create($savedAccount->id, $saved->id, AccountRoleEnum::Owner),
                    );
                    $this->notificationPreferenceLifecycleService->createDefaults($saved->id, $savedAccount->id);
                }

                $this->userLifecycleService->afterUserPersisted(
                    $saved,
                    created: true,
                    accountId: $account?->id,
                );

                return $saved;
            },
        );

        return UserRegisterModelMapper::fromModel($savedUser);
    }
}
