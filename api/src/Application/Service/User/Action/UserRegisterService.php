<?php

declare(strict_types=1);

namespace App\Application\Service\User\Action;

use App\Application\Mapper\User\UserRegisterModelMapper;
use App\Application\Model\User\Action\UserRegisterModel;
use App\Application\Model\User\Read\UserRegisterResponseModel;
use App\Application\Model\User\UserModel;
use App\Application\Policy\User\PasswordPolicy;
use App\Application\Policy\User\RegisterUserPolicy;
use App\Application\Port\PasswordHasherInterface;
use App\Application\Port\TransactionManagerInterface;
use App\Application\Port\User\UserRepositoryInterface;
use App\Application\Service\User\Lifecycle\UserLifecycleService;
use App\Application\ValueObject\Common\EmailVo;
use App\Application\ValueObject\Common\PhoneVo;

final readonly class UserRegisterService
{
    public function __construct(
        private RegisterUserPolicy $registerUserPolicy,
        private PasswordPolicy $passwordPolicy,
        private UserRepositoryInterface $userRepository,
        private PasswordHasherInterface $passwordHasher,
        private UserLifecycleService $userLifecycleService,
        private TransactionManagerInterface $transactionManager,
    ) {
    }

    public function execute(UserRegisterModel $model): UserRegisterResponseModel
    {
        $email = new EmailVo($model->email);

        $this->registerUserPolicy->assertEmailAvailable($email, $this->userRepository->existsByEmail($email));
        $this->passwordPolicy->assertValid($model->password);

        $user = UserModel::create(
            email: $email,
            passwordHash: $this->passwordHasher->hash($model->password),
            fname: $model->fname,
            lname: $model->lname,
            city: $model->location?->city,
            phone: $model->phone !== null ? new PhoneVo($model->phone) : null,
        );

        $savedUser = $this->transactionManager->run(
            function () use ($user): UserModel {
                $saved = $this->userRepository->save($user);
                $this->userLifecycleService->afterUserPersisted($saved, created: true);

                return $saved;
            },
        );

        return UserRegisterModelMapper::fromModel($savedUser);
    }
}
