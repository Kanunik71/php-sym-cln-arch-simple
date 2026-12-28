<?php

declare(strict_types=1);

namespace App\Presentation\Controller\Auth;

use App\Application\Model\User\Action\UserLoginModel;
use App\Application\Model\User\Action\UserLogoutModel;
use App\Application\Model\User\Action\UserRefreshModel;
use App\Application\Model\User\Action\UserRegisterModel;
use App\Application\Model\User\Action\UserSwitchAccountModel;
use App\Application\UseCase\User\Action\UserLoginUseCase;
use App\Application\UseCase\User\Action\UserLogoutUseCase;
use App\Application\UseCase\User\Action\UserRefreshUseCase;
use App\Application\UseCase\User\Action\UserRegisterUseCase;
use App\Application\UseCase\User\Action\UserSwitchAccountUseCase;
use App\Presentation\Controller\BaseController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\IsGranted;

#[Route('/api/auth', name: 'auth_')]
final class AuthController extends BaseController
{
    public function __construct(
        private readonly UserRegisterUseCase $registerUser,
        private readonly UserLoginUseCase $loginUser,
        private readonly UserRefreshUseCase $refreshUser,
        private readonly UserLogoutUseCase $logoutUser,
        private readonly UserSwitchAccountUseCase $switchAccount,
    ) {
    }

    #[Route('/register', name: 'register', methods: ['POST'])]
    public function register(Request $request): JsonResponse
    {
        $result = $this->registerUser->execute(
            $this->parse(fn () => UserRegisterModel::fromArray($this->requestPayload($request))),
        );

        return $this->json($result, Response::HTTP_CREATED);
    }

    #[Route('/login', name: 'login', methods: ['POST'])]
    public function login(Request $request): JsonResponse
    {
        $result = $this->loginUser->execute(
            $this->parse(fn () => UserLoginModel::fromArray($this->requestPayload($request))),
        );

        return $this->json($result);
    }

    #[Route('/refresh', name: 'refresh', methods: ['POST'])]
    public function refresh(Request $request): JsonResponse
    {
        $result = $this->refreshUser->execute(
            $this->parse(fn () => UserRefreshModel::fromArray($this->requestPayload($request))),
        );

        return $this->json($result);
    }

    #[Route('/logout', name: 'logout', methods: ['POST'])]
    public function logout(Request $request): JsonResponse
    {
        $this->logoutUser->execute(
            $this->parse(fn () => UserLogoutModel::fromArray($this->requestPayload($request))),
        );

        return new JsonResponse(null, Response::HTTP_NO_CONTENT);
    }

    #[Route('/switch-account', name: 'switch_account', methods: ['POST'])]
    #[IsGranted('ROLE_USER')]
    public function switchAccount(Request $request): JsonResponse
    {
        $result = $this->switchAccount->execute(
            $this->parse(fn () => UserSwitchAccountModel::fromArray($this->requestPayload($request))),
            currentUserId: $this->getCurrentUserId(),
        );

        return $this->json($result);
    }
}
