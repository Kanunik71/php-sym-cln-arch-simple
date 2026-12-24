<?php

declare(strict_types=1);

namespace App\Application\UseCase\User\Action;

use App\Application\Exception\User\UserAlreadyExistsException;
use App\Application\Exception\ValidationException;
use App\Application\Mapper\User\UserRegisterModelMapper;
use App\Application\Model\User\Action\UserRegisterModel;
use App\Application\Model\User\Read\UserRegisterSuccessModel;
use App\Application\Model\User\UserModel;
use App\Application\Policy\User\PasswordPolicy;
use App\Application\Policy\User\RegisterUserPolicy;
use App\Application\Port\PasswordHasherInterface;
use App\Application\Port\TransactionManagerInterface;
use App\Application\Port\User\UserRepositoryInterface;
use App\Application\Service\Notification\Lifecycle\NotificationPreferenceLifecycleService;
use App\Application\Service\User\Lifecycle\UserLifecycleService;

final readonly class UserRegisterUseCase
{
    public function __construct(
        private RegisterUserPolicy $registerUserPolicy,
        private PasswordPolicy $passwordPolicy,
        private UserRepositoryInterface $userRepository,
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

        $savedUser = $this->transactionManager->run(
            function () use ($user): UserModel {
                $saved = $this->userRepository->save($user);
                $this->userLifecycleService->afterUserPersisted($saved, created: true);
                $this->notificationPreferenceLifecycleService->createDefaults($saved->getId());

                return $saved;
            },
        );

        return UserRegisterModelMapper::fromModel($savedUser);
    }
}
