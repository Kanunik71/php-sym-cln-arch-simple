<?php

declare(strict_types=1);

namespace App\Tests\Integration\Auth;

use App\Application\Enum\Account\AccountRoleEnum;
use App\Application\Exception\ErrorCodeEnum;
use App\Application\Model\Account\Action\AccountCreateModel;
use App\Application\Model\Account\Read\AccountViewModel;
use App\Application\Model\Auth\RefreshTokenModel;
use App\Application\Model\User\Action\UserLoginModel;
use App\Application\Model\User\Action\UserLogoutModel;
use App\Application\Model\User\Action\UserRefreshModel;
use App\Application\Model\User\Action\UserRegisterModel;
use App\Application\Model\User\Action\UserSwitchAccountModel;
use App\Application\Model\User\Read\UserLoginSuccessModel;
use App\Application\Model\User\Read\UserRegisterSuccessModel;
use App\Application\Model\User\UserLocationModel;
use App\Application\ValueObject\Account\AccountNameVo;
use App\Application\ValueObject\Common\EmailVo;
use App\Shared\Utils\UidUtils;
use App\Tests\DatabaseWebTestCase;
use DateTimeImmutable;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Response;

final class AuthControllerTest extends DatabaseWebTestCase
{
    public function testRegisterAndLoginFlow(): void
    {
        $client = $this->createClientAndResetDatabase();

        $register = new UserRegisterModel(
            email: new EmailVo('john@example.com'),
            password: 'secret123',
            fname: 'John',
            lname: 'Doe',
        );

        $this->requestJson($client, 'POST', '/api/auth/register', $register->toArray());

        $this->assertSame(Response::HTTP_CREATED, $client->getResponse()->getStatusCode());

        $registerPayload = $this->decodeJsonResponse($client);
        foreach (['id', 'fname', 'lname', 'email', 'location', 'phone'] as $field) {
            $this->assertArrayHasKey($field, $registerPayload);
        }
        foreach (['createdAt', 'avatar', 'token', 'refreshToken', 'accountIds'] as $field) {
            $this->assertArrayNotHasKey($field, $registerPayload);
        }

        $registerModel = UserRegisterSuccessModel::fromArray($registerPayload);
        $this->assertSame($register->email->toString(), $registerModel->email);
        $this->assertNull($registerModel->location);

        $loginModel = $this->login($client, $register->email->toString(), $register->password);

        $this->assertNotEmpty($loginModel->token);
        $this->assertNotEmpty($loginModel->refreshToken);
        $this->assertSame('Bearer', $loginModel->tokenType);
        $this->assertSame(900, $loginModel->expiresIn);
        $this->assertNull($loginModel->accountId);
        $this->assertSame(['ROLE_USER'], $this->jwtPayload($loginModel->token)['roles']);
        $this->assertNull($this->jwtPayload($loginModel->token)['accountId']);
    }

    public function testRegisterWithoutAccountAllowsAccountlessLogin(): void
    {
        $client = $this->createClientAndResetDatabase();
        $this->register($client, 'accountless@example.com');

        $login = $this->login($client, 'accountless@example.com', 'secret123');

        $this->assertNull($login->accountId);
        $this->assertNotEmpty($login->token);

        $client->request('GET', '/api/users', server: $this->authorizedServer($login->token));
        $this->assertSame(Response::HTTP_FORBIDDEN, $client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::AccountRequired, $this->decodeErrorModel($client)->codeId);
    }

    public function testRegisterWithAccountCreatesOwnerAccount(): void
    {
        $client = $this->createClientAndResetDatabase();
        $this->register($client, 'owner@example.com', 'Acme');

        $login = $this->login($client, 'owner@example.com', 'secret123');
        $this->assertNotNull($login->accountId);

        $payload = $this->jwtPayload($login->token);
        $this->assertSame(['ROLE_USER', 'ROLE_ACCOUNT'], $payload['roles']);
        $this->assertSame($login->accountId, $payload['accountId']);

        $client->request('GET', '/api/accounts', server: $this->authorizedServer($login->token));
        $this->assertSame(Response::HTTP_OK, $client->getResponse()->getStatusCode());
        $accounts = $this->decodeModelList($client, AccountViewModel::class);
        $this->assertCount(1, $accounts);
        $this->assertSame($login->accountId, $accounts[0]->id);
        $this->assertSame('Acme', $accounts[0]->name);
        $this->assertSame(AccountRoleEnum::Owner, $accounts[0]->role);

        $client->request('GET', '/api/users', server: $this->authorizedServer($login->token));
        $this->assertSame(Response::HTTP_OK, $client->getResponse()->getStatusCode());

        $this->bed->clear();
        $storedUser = $this->bed->findUserByEmail('owner@example.com');
        $this->assertNotNull($storedUser);
        $this->assertSame($login->accountId, $storedUser->lastAccountId);
    }

    public function testRegisterWithInvalidAccountNameReturnsUnprocessableEntity(): void
    {
        $client = $this->createClientAndResetDatabase();

        $this->requestJson($client, 'POST', '/api/auth/register', [
            'email' => 'blank@example.com',
            'password' => 'secret123',
            'accountName' => '   ',
        ]);

        $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::ValidationError, $this->decodeErrorModel($client)->codeId);
        $this->assertFalse($this->bed->userExistsByEmail('blank@example.com'));

        $this->requestJson($client, 'POST', '/api/auth/register', [
            'email' => 'long@example.com',
            'password' => 'secret123',
            'accountName' => str_repeat('a', 256),
        ]);

        $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::ValidationError, $this->decodeErrorModel($client)->codeId);
        $this->assertFalse($this->bed->userExistsByEmail('long@example.com'));
    }

    public function testLoginWithAccountIdReturnsTokens(): void
    {
        $client = $this->createClientAndResetDatabase();
        $user = $this->bed->createUser(email: 'accounts@example.com', password: 'secret123');
        $accountA = $this->bed->createOwnedAccount($user);
        $accountB = $this->bed->createAccountFor($user->getId(), 'Second');

        $login = $this->login($client, 'accounts@example.com', 'secret123', $accountB);

        $this->assertSame($accountB, $login->accountId);
        foreach (['token', 'refreshToken'] as $field) {
            $this->assertNotEmpty($login->{$field});
        }
        $this->assertSame(['ROLE_USER', 'ROLE_ACCOUNT'], $this->jwtPayload($login->token)['roles']);
        $this->assertSame($accountB, $this->jwtPayload($login->token)['accountId']);

        $this->bed->clear();
        $storedUser = $this->bed->findUserByEmail('accounts@example.com');
        $this->assertSame($accountB, $storedUser?->lastAccountId);
        $this->assertNotSame('', $accountA);

        $this->requestJson($client, 'POST', '/api/auth/login', (new UserLoginModel(
            email: new EmailVo('accounts@example.com'),
            password: 'secret123',
            accountId: $this->bed->createAccountFor(
                $this->bed->createUser(email: 'stranger@example.com')->getId(),
                'Foreign',
            ),
        ))->toArray());

        $this->assertSame(Response::HTTP_NOT_FOUND, $client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::AccountNotFound, $this->decodeErrorModel($client)->codeId);
    }

    public function testLoginWithoutAccountsReturnsAccountlessToken(): void
    {
        $client = $this->createClientAndResetDatabase();
        $this->bed->createUser(email: 'no-accounts@example.com', password: 'secret123');

        $login = $this->login($client, 'no-accounts@example.com', 'secret123');

        $this->assertNull($login->accountId);
        $payload = $this->jwtPayload($login->token);
        $this->assertSame(['ROLE_USER'], $payload['roles']);
        $this->assertNull($payload['accountId']);

        $client->request('GET', '/api/users', server: $this->authorizedServer($login->token));
        $this->assertSame(Response::HTTP_FORBIDDEN, $client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::AccountRequired, $this->decodeErrorModel($client)->codeId);
    }

    public function testLoginWithUppercaseAccountIdProducesUsableToken(): void
    {
        $client = $this->createClientAndResetDatabase();
        $user = $this->bed->createUser(email: 'upper-login@example.com', password: 'secret123');
        $accountId = $this->bed->createOwnedAccount($user);

        $this->requestJson($client, 'POST', '/api/auth/login', (new UserLoginModel(
            email: new EmailVo('upper-login@example.com'),
            password: 'secret123',
            accountId: strtoupper($accountId),
        ))->toArray());

        $this->assertSame(Response::HTTP_OK, $client->getResponse()->getStatusCode());
        $login = $this->decodeModel($client, UserLoginSuccessModel::class);
        $this->assertSame($accountId, $login->accountId);
        $this->assertSame($accountId, $this->jwtPayload($login->token)['accountId']);

        $client->request('GET', '/api/users', server: $this->authorizedServer($login->token));
        $this->assertSame(Response::HTTP_OK, $client->getResponse()->getStatusCode());
    }

    public function testSwitchAccountWithUppercaseAccountIdProducesUsableToken(): void
    {
        $client = $this->createClientAndResetDatabase();
        $user = $this->bed->createUser(email: 'upper-switch@example.com', password: 'secret123');
        $accountA = $this->bed->createOwnedAccount($user);
        $accountB = $this->bed->createAccountFor($user->getId(), 'Second');
        $loginA = $this->login($client, 'upper-switch@example.com', 'secret123', $accountA);

        $this->requestJson(
            $client,
            'POST',
            '/api/auth/switch-account',
            (new UserSwitchAccountModel(strtoupper($accountB)))->toArray(),
            server: $this->authorizedServer($loginA->token),
        );

        $this->assertSame(Response::HTTP_OK, $client->getResponse()->getStatusCode());
        $switched = $this->decodeModel($client, UserLoginSuccessModel::class);
        $this->assertSame($accountB, $switched->accountId);
        $this->assertSame($accountB, $this->jwtPayload($switched->token)['accountId']);

        $client->request('GET', '/api/users', server: $this->authorizedServer($switched->token));
        $this->assertSame(Response::HTTP_OK, $client->getResponse()->getStatusCode());
    }

    public function testRefreshRejectsExpiredToken(): void
    {
        $client = $this->createClientAndResetDatabase();
        $user = $this->bed->createUser(email: 'expired-http@example.com', password: 'secret123');
        $this->bed->createOwnedAccount($user);
        $plainToken = 'rt_expired_http';
        $this->bed->run(fn () => $this->bed->refreshTokenRepository()->save(RefreshTokenModel::create(
            userId: $user->getId(),
            accountId: null,
            tokenHash: hash('sha256', $plainToken),
            familyId: UidUtils::generateString(),
            expiresAt: new DateTimeImmutable('-1 minute'),
        )));

        $this->requestJson($client, 'POST', '/api/auth/refresh', (new UserRefreshModel(
            refreshToken: $plainToken,
        ))->toArray());

        $this->assertSame(Response::HTTP_UNAUTHORIZED, $client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::InvalidRefreshToken, $this->decodeErrorModel($client)->codeId);
    }

    public function testRegisterWithSoftDeletedUserEmailReturnsConflict(): void
    {
        $client = $this->createClientAndResetDatabase();
        $user = $this->bed->createUser(email: 'deleted-email@example.com', password: 'secret123');
        $this->bed->run(fn () => $this->bed->userRepository()->delete($user));

        $this->requestJson($client, 'POST', '/api/auth/register', (new UserRegisterModel(
            email: new EmailVo('deleted-email@example.com'),
            password: 'secret123',
        ))->toArray());

        $this->assertSame(Response::HTTP_CONFLICT, $client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::UserAlreadyExists, $this->decodeErrorModel($client)->codeId);
    }

    public function testRefreshAccountlessSessionKeepsAccountless(): void
    {
        $client = $this->createClientAndResetDatabase();
        $login = $this->registerAndLogin($client, 'refresh-accountless@example.com');

        $this->requestJson($client, 'POST', '/api/auth/refresh', (new UserRefreshModel(
            refreshToken: $login->refreshToken,
        ))->toArray());

        $this->assertSame(Response::HTTP_OK, $client->getResponse()->getStatusCode());
        $refreshed = $this->decodeModel($client, UserLoginSuccessModel::class);
        $this->assertNull($refreshed->accountId);
        $this->assertSame(['ROLE_USER'], $this->jwtPayload($refreshed->token)['roles']);

        $client->request('GET', '/api/users', server: $this->authorizedServer($refreshed->token));
        $this->assertSame(Response::HTTP_FORBIDDEN, $client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::AccountRequired, $this->decodeErrorModel($client)->codeId);
    }

    public function testRefreshAfterAccountSwitchIsRejected(): void
    {
        $client = $this->createClientAndResetDatabase();
        $user = $this->bed->createUser(email: 'refresh-switch@example.com', password: 'secret123');
        $accountA = $this->bed->createOwnedAccount($user);
        $accountB = $this->bed->createAccountFor($user->getId(), 'B');

        $loginA = $this->login($client, 'refresh-switch@example.com', 'secret123', $accountA);
        $this->login($client, 'refresh-switch@example.com', 'secret123', $accountB);

        $this->requestJson($client, 'POST', '/api/auth/refresh', (new UserRefreshModel(
            refreshToken: $loginA->refreshToken,
        ))->toArray());

        $this->assertSame(Response::HTTP_UNAUTHORIZED, $client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::InvalidRefreshToken, $this->decodeErrorModel($client)->codeId);

        $client->request('GET', '/api/users', server: $this->authorizedServer($loginA->token));
        $this->assertSame(Response::HTTP_UNAUTHORIZED, $client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::InvalidCredentials, $this->decodeErrorModel($client)->codeId);
    }

    public function testSwitchAccountReturnsNewTokens(): void
    {
        $client = $this->createClientAndResetDatabase();
        $user = $this->bed->createUser(email: 'switch@example.com', password: 'secret123');
        $accountA = $this->bed->createOwnedAccount($user);
        $accountB = $this->bed->createAccountFor($user->getId(), 'B');

        $loginA = $this->login($client, 'switch@example.com', 'secret123', $accountA);

        $this->requestJson(
            $client,
            'POST',
            '/api/auth/switch-account',
            (new UserSwitchAccountModel($accountB))->toArray(),
            server: $this->authorizedServer($loginA->token),
        );

        $this->assertSame(Response::HTTP_OK, $client->getResponse()->getStatusCode());
        $switched = $this->decodeModel($client, UserLoginSuccessModel::class);
        $this->assertSame($accountB, $switched->accountId);
        $this->assertNotSame($loginA->token, $switched->token);
        $this->assertNotSame($loginA->refreshToken, $switched->refreshToken);
        $payload = $this->jwtPayload($switched->token);
        $this->assertSame($accountB, $payload['accountId']);
        $this->assertSame(['ROLE_USER', 'ROLE_ACCOUNT'], $payload['roles']);

        $this->bed->clear();
        $storedUser = $this->bed->findUserByEmail('switch@example.com');
        $this->assertSame($accountB, $storedUser?->lastAccountId);

        $client->request('GET', '/api/users', server: $this->authorizedServer($loginA->token));
        $this->assertSame(Response::HTTP_UNAUTHORIZED, $client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::InvalidCredentials, $this->decodeErrorModel($client)->codeId);

        $this->requestJson($client, 'POST', '/api/auth/refresh', (new UserRefreshModel(
            refreshToken: $loginA->refreshToken,
        ))->toArray());
        $this->assertSame(Response::HTTP_UNAUTHORIZED, $client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::InvalidRefreshToken, $this->decodeErrorModel($client)->codeId);

        $client->request('GET', '/api/users', server: $this->authorizedServer($switched->token));
        $this->assertSame(Response::HTTP_OK, $client->getResponse()->getStatusCode());
    }

    public function testSwitchAccountFromAccountlessToken(): void
    {
        $client = $this->createClientAndResetDatabase();
        $login = $this->registerAndLogin($client, 'switch-accountless@example.com');
        $this->assertNull($login->accountId);

        $this->requestJson(
            $client,
            'POST',
            '/api/accounts',
            (new AccountCreateModel(new AccountNameVo('First')))->toArray(),
            server: $this->authorizedServer($login->token),
        );
        $this->assertSame(Response::HTTP_CREATED, $client->getResponse()->getStatusCode());
        $account = $this->decodeModel($client, AccountViewModel::class);

        $client->request('GET', '/api/users', server: $this->authorizedServer($login->token));
        $this->assertSame(Response::HTTP_FORBIDDEN, $client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::AccountRequired, $this->decodeErrorModel($client)->codeId);

        $this->requestJson(
            $client,
            'POST',
            '/api/auth/switch-account',
            (new UserSwitchAccountModel($account->id))->toArray(),
            server: $this->authorizedServer($login->token),
        );
        $this->assertSame(Response::HTTP_OK, $client->getResponse()->getStatusCode());
        $switched = $this->decodeModel($client, UserLoginSuccessModel::class);
        $this->assertSame($account->id, $switched->accountId);
        $this->assertSame($account->id, $this->jwtPayload($switched->token)['accountId']);

        $client->request('GET', '/api/users', server: $this->authorizedServer($switched->token));
        $this->assertSame(Response::HTTP_OK, $client->getResponse()->getStatusCode());

        $client->request('GET', '/api/accounts', server: $this->authorizedServer($login->token));
        $this->assertTrue($client->getResponse()->isSuccessful());
    }

    public function testSwitchAccountRejectsForeignAccountReturnsNotFound(): void
    {
        $client = $this->createClientAndResetDatabase();
        $user = $this->bed->createUser(email: 'switch-foreign@example.com', password: 'secret123');
        $ownAccountId = $this->bed->createOwnedAccount($user);
        $other = $this->bed->createUser(email: 'other-owner@example.com');
        $foreignAccountId = $this->bed->createOwnedAccount($other);
        $login = $this->login($client, 'switch-foreign@example.com', 'secret123', $ownAccountId);

        $this->requestJson(
            $client,
            'POST',
            '/api/auth/switch-account',
            (new UserSwitchAccountModel($foreignAccountId))->toArray(),
            server: $this->authorizedServer($login->token),
        );

        $this->assertSame(Response::HTTP_NOT_FOUND, $client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::AccountNotFound, $this->decodeErrorModel($client)->codeId);

        $this->bed->clear();
        $storedUser = $this->bed->findUserByEmail('switch-foreign@example.com');
        $this->assertSame($ownAccountId, $storedUser?->lastAccountId);
    }

    public function testSwitchAccountRejectsInvalidPayload(): void
    {
        $client = $this->createClientAndResetDatabase();
        $login = $this->registerAndLogin($client, 'switch-invalid@example.com');

        $this->requestJson(
            $client,
            'POST',
            '/api/auth/switch-account',
            ['accountId' => 'not-a-uuid'],
            server: $this->authorizedServer($login->token),
        );

        $this->assertSame(Response::HTTP_BAD_REQUEST, $client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::ValidationError, $this->decodeErrorModel($client)->codeId);

        $this->requestJson($client, 'POST', '/api/auth/switch-account', [
            'accountId' => '00000000-0000-7000-8000-000000000001',
        ]);
        $this->assertSame(Response::HTTP_UNAUTHORIZED, $client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::InvalidCredentials, $this->decodeErrorModel($client)->codeId);
    }

    public function testRegisterRejectsShortPassword(): void
    {
        $client = $this->createClientAndResetDatabase();

        $this->requestJson($client, 'POST', '/api/auth/register', [
            'email' => 'short@example.com',
            'password' => '12345',
        ]);

        $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $client->getResponse()->getStatusCode());

        $error = $this->decodeErrorModel($client);
        $this->assertSame(ErrorCodeEnum::ValidationError, $error->codeId);
    }

    public function testLoginRejectsWrongPassword(): void
    {
        $client = $this->createClientAndResetDatabase();

        $this->requestJson($client, 'POST', '/api/auth/register', [
            'email' => 'john@example.com',
            'password' => 'secret123',
        ]);
        $this->assertSame(Response::HTTP_CREATED, $client->getResponse()->getStatusCode());

        $this->requestJson($client, 'POST', '/api/auth/login', [
            'email' => 'john@example.com',
            'password' => 'wrong-password',
        ]);

        $this->assertSame(Response::HTTP_UNAUTHORIZED, $client->getResponse()->getStatusCode());

        $error = $this->decodeErrorModel($client);
        $this->assertSame(ErrorCodeEnum::InvalidCredentials, $error->codeId);
    }

    public function testLoginRejectsUnknownEmail(): void
    {
        $client = $this->createClientAndResetDatabase();

        $this->requestJson($client, 'POST', '/api/auth/login', [
            'email' => 'nobody@example.com',
            'password' => 'secret123',
        ]);

        $this->assertSame(Response::HTTP_UNAUTHORIZED, $client->getResponse()->getStatusCode());

        $error = $this->decodeErrorModel($client);
        $this->assertSame(ErrorCodeEnum::InvalidCredentials, $error->codeId);
    }

    public function testRefreshRotatesToken(): void
    {
        $client = $this->createClientAndResetDatabase();
        $login = $this->registerAndLogin($client, 'refresh@example.com');

        $this->requestJson($client, 'POST', '/api/auth/refresh', (new UserRefreshModel(
            refreshToken: $login->refreshToken,
        ))->toArray());

        $this->assertSame(Response::HTTP_OK, $client->getResponse()->getStatusCode());

        $refreshed = $this->decodeModel($client, UserLoginSuccessModel::class);
        $this->assertNotSame($login->refreshToken, $refreshed->refreshToken);
        $this->assertNotEmpty($refreshed->token);

        $this->requestJson($client, 'POST', '/api/auth/refresh', (new UserRefreshModel(
            refreshToken: $login->refreshToken,
        ))->toArray());

        $this->assertSame(Response::HTTP_UNAUTHORIZED, $client->getResponse()->getStatusCode());
        $this->assertSame(
            ErrorCodeEnum::InvalidRefreshToken,
            $this->decodeErrorModel($client)->codeId,
        );
    }

    public function testRefreshReuseRevokesFamily(): void
    {
        $client = $this->createClientAndResetDatabase();
        $login = $this->registerAndLogin($client, 'reuse@example.com');

        $this->requestJson($client, 'POST', '/api/auth/refresh', (new UserRefreshModel(
            refreshToken: $login->refreshToken,
        ))->toArray());

        $refreshed = $this->decodeModel($client, UserLoginSuccessModel::class);

        $this->requestJson($client, 'POST', '/api/auth/refresh', (new UserRefreshModel(
            refreshToken: $login->refreshToken,
        ))->toArray());
        $this->assertSame(Response::HTTP_UNAUTHORIZED, $client->getResponse()->getStatusCode());

        $this->requestJson($client, 'POST', '/api/auth/refresh', (new UserRefreshModel(
            refreshToken: $refreshed->refreshToken,
        ))->toArray());
        $this->assertSame(Response::HTTP_UNAUTHORIZED, $client->getResponse()->getStatusCode());
    }

    public function testLogoutRevokesRefreshToken(): void
    {
        $client = $this->createClientAndResetDatabase();
        $login = $this->registerAndLogin($client, 'logout@example.com');

        $this->requestJson($client, 'POST', '/api/auth/logout', (new UserLogoutModel(
            refreshToken: $login->refreshToken,
        ))->toArray());

        $this->assertSame(Response::HTTP_NO_CONTENT, $client->getResponse()->getStatusCode());

        $this->requestJson($client, 'POST', '/api/auth/refresh', (new UserRefreshModel(
            refreshToken: $login->refreshToken,
        ))->toArray());

        $this->assertSame(Response::HTTP_UNAUTHORIZED, $client->getResponse()->getStatusCode());
    }

    public function testLogoutIsIdempotent(): void
    {
        $client = $this->createClientAndResetDatabase();

        $this->requestJson($client, 'POST', '/api/auth/logout', [
            'refreshToken' => 'rt_unknown',
        ]);

        $this->assertSame(Response::HTTP_NO_CONTENT, $client->getResponse()->getStatusCode());
    }

    public function testRegisterDuplicateEmailReturnsConflict(): void
    {
        $client = $this->createClientAndResetDatabase();

        $register = new UserRegisterModel(
            email: new EmailVo('duplicate@example.com'),
            password: 'secret123',
            fname: 'John',
            lname: 'Doe',
        );

        $this->requestJson($client, 'POST', '/api/auth/register', $register->toArray());
        $this->requestJson($client, 'POST', '/api/auth/register', $register->toArray());

        $this->assertSame(Response::HTTP_CONFLICT, $client->getResponse()->getStatusCode());

        $error = $this->decodeErrorModel($client);
        $this->assertSame(ErrorCodeEnum::UserAlreadyExists, $error->codeId);
    }

    public function testRegisterWithCity(): void
    {
        $client = $this->createClientAndResetDatabase();

        $register = new UserRegisterModel(
            email: new EmailVo('john@example.com'),
            password: 'secret123',
            fname: 'John',
            lname: 'Doe',
            location: new UserLocationModel(city: 'Berlin'),
        );

        $this->requestJson($client, 'POST', '/api/auth/register', $register->toArray());

        $this->assertSame(Response::HTTP_CREATED, $client->getResponse()->getStatusCode());

        $registerModel = $this->decodeModel($client, UserRegisterSuccessModel::class);
        $this->assertSame($register->location?->city, $registerModel->location?->city);
    }

    public function testRegisterWithoutNames(): void
    {
        $client = $this->createClientAndResetDatabase();

        $register = new UserRegisterModel(
            email: new EmailVo('noname@example.com'),
            password: 'secret123',
        );

        $this->requestJson($client, 'POST', '/api/auth/register', $register->toArray());

        $this->assertSame(Response::HTTP_CREATED, $client->getResponse()->getStatusCode());

        $registerModel = $this->decodeModel($client, UserRegisterSuccessModel::class);
        $this->assertSame($register->email->toString(), $registerModel->email);
        $this->assertNull($registerModel->fname);
        $this->assertNull($registerModel->lname);
    }

    private function register(
        KernelBrowser $client,
        string $email,
        ?string $accountName = null,
    ): UserRegisterSuccessModel {
        $register = new UserRegisterModel(
            email: new EmailVo($email),
            password: 'secret123',
            accountName: $accountName !== null ? new AccountNameVo($accountName) : null,
        );

        $this->requestJson($client, 'POST', '/api/auth/register', $register->toArray());
        $this->assertSame(Response::HTTP_CREATED, $client->getResponse()->getStatusCode());

        return $this->decodeModel($client, UserRegisterSuccessModel::class);
    }

    private function registerAndLogin(KernelBrowser $client, string $email): UserLoginSuccessModel
    {
        $this->register($client, $email);

        return $this->login($client, $email, 'secret123');
    }

    private function login(
        KernelBrowser $client,
        string $email,
        string $password,
        ?string $accountId = null,
    ): UserLoginSuccessModel {
        $this->requestJson($client, 'POST', '/api/auth/login', (new UserLoginModel(
            email: new EmailVo($email),
            password: $password,
            accountId: $accountId,
        ))->toArray());

        $this->assertSame(Response::HTTP_OK, $client->getResponse()->getStatusCode());

        return $this->decodeModel($client, UserLoginSuccessModel::class);
    }

    /** @return array<string, mixed> */
    private function jwtPayload(string $token): array
    {
        $parts = explode('.', $token);
        $this->assertCount(3, $parts);
        $decoded = base64_decode(strtr($parts[1], '-_', '+/'), true);
        $this->assertIsString($decoded);
        $payload = json_decode($decoded, true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($payload);

        /** @var array<string, mixed> $result */
        $result = $payload;

        return $result;
    }
}
