<?php

declare(strict_types=1);

namespace App\Tests\Integration\Account;

use App\Application\Enum\Account\AccountRoleEnum;
use App\Application\Exception\ErrorCodeEnum;
use App\Application\Model\Account\Action\AccountCreateModel;
use App\Application\Model\Account\Action\AccountMemberAddModel;
use App\Application\Model\Account\Action\AccountUpdateModel;
use App\Application\Model\Account\Read\AccountMemberViewModel;
use App\Application\Model\Account\Read\AccountViewModel;
use App\Application\Model\Auth\RefreshTokenModel;
use App\Application\Model\Notification\NotificationPreferencesModel;
use App\Application\Model\User\Action\UserLoginModel;
use App\Application\Model\User\Read\UserLoginSuccessModel;
use App\Application\ValueObject\Account\AccountNameVo;
use App\Application\ValueObject\Common\EmailVo;
use App\Shared\Utils\UidUtils;
use App\Tests\AuthenticatedWebTestCase;
use DateTimeImmutable;
use Symfony\Component\HttpFoundation\Response;

final class AccountControllerTest extends AuthenticatedWebTestCase
{
    public function testListAccountsReturnsOwnAccounts(): void
    {
        $this->createAuthenticatedClient();
        $other = $this->bed->createUser(email: 'other-owner@example.com');
        $secondAccountId = $this->bed->createOwnedAccount($other, 'Second');
        $this->bed->addAccountMember($secondAccountId, $this->demoUser->getId(), AccountRoleEnum::Admin);

        $outsider = $this->bed->createUser(email: 'outsider@example.com');
        $foreignAccountId = $this->bed->createOwnedAccount($outsider, 'Foreign');

        $this->client->request('GET', '/api/accounts', server: $this->demoAuthorizedServer());

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        $accounts = $this->decodeModelList($this->client, AccountViewModel::class);
        self::assertCount(2, $accounts);

        $byId = [];
        foreach ($accounts as $account) {
            $byId[$account->id] = $account;
        }

        self::assertArrayHasKey($this->demoAccountId(), $byId);
        self::assertArrayHasKey($secondAccountId, $byId);
        self::assertArrayNotHasKey($foreignAccountId, $byId);
        self::assertSame(AccountRoleEnum::Owner, $byId[$this->demoAccountId()]->role);
        self::assertSame(AccountRoleEnum::Admin, $byId[$secondAccountId]->role);
    }

    public function testListAccountsFromAccountlessToken(): void
    {
        $this->createAccountlessAuthenticatedClient('accountless-list@example.com');
        $accountId = $this->bed->createOwnedAccount($this->demoUser, 'Owned');

        $this->client->request('GET', '/api/accounts', server: $this->demoAuthorizedServer());

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        $accounts = $this->decodeModelList($this->client, AccountViewModel::class);
        self::assertCount(1, $accounts);
        self::assertSame($accountId, $accounts[0]->id);
        self::assertSame(AccountRoleEnum::Owner, $accounts[0]->role);
    }

    public function testListAccountsRequiresAuthentication(): void
    {
        $client = $this->createClientAndResetDatabase();
        $client->request('GET', '/api/accounts');

        self::assertSame(Response::HTTP_UNAUTHORIZED, $client->getResponse()->getStatusCode());
        self::assertSame(ErrorCodeEnum::InvalidCredentials, $this->decodeErrorModel($client)->codeId);
    }

    public function testCreateAccountReturnsCreated(): void
    {
        $this->createAuthenticatedClient();

        $this->requestJson(
            $this->client,
            'POST',
            '/api/accounts',
            (new AccountCreateModel(new AccountNameVo('Demo')))->toArray(),
            server: $this->demoAuthorizedServer(),
        );

        self::assertSame(Response::HTTP_CREATED, $this->client->getResponse()->getStatusCode());
        $account = $this->decodeModel($this->client, AccountViewModel::class);
        self::assertSame('Demo', $account->name);
        self::assertSame($this->demoUser->getId(), $account->ownerId);
        self::assertSame(AccountRoleEnum::Owner, $account->role);
        self::assertNotSame($this->demoAccountId(), $account->id);

        $membership = $this->bed->accountRepository()->findActiveMembership($this->demoUser->getId(), $account->id);
        self::assertNotNull($membership);
        self::assertSame(AccountRoleEnum::Owner, $membership->role);
        self::assertNotNull($this->bed->findNotificationPreferences($this->demoUser->getId(), $account->id));

        $this->client->request('GET', '/api/accounts', server: $this->demoAuthorizedServer());
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        self::assertCount(2, $this->decodeModelList($this->client, AccountViewModel::class));
    }

    public function testCreateAccountRejectsBlankName(): void
    {
        $this->createAuthenticatedClient();

        $this->requestJson(
            $this->client,
            'POST',
            '/api/accounts',
            ['name' => '   '],
            server: $this->demoAuthorizedServer(),
        );

        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->client->getResponse()->getStatusCode());
        self::assertSame(ErrorCodeEnum::ValidationError, $this->decodeErrorModel($this->client)->codeId);
    }

    public function testUpdateAccountReturnsOk(): void
    {
        $this->createAuthenticatedClient();

        $this->requestJson(
            $this->client,
            'PUT',
            '/api/accounts/'.$this->demoAccountId(),
            (new AccountUpdateModel(new AccountNameVo('Renamed')))->toArray(),
            server: $this->demoAuthorizedServer(),
        );

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        $updated = $this->decodeModel($this->client, AccountViewModel::class);
        self::assertSame($this->demoAccountId(), $updated->id);
        self::assertSame('Renamed', $updated->name);
        self::assertSame(AccountRoleEnum::Owner, $updated->role);
    }

    public function testUpdateAccountByNonOwnerReturnsForbidden(): void
    {
        $this->createAuthenticatedClient();
        $other = $this->bed->createUser(email: 'owner@example.com');
        $otherAccountId = $this->bed->createOwnedAccount($other, 'Other');
        $this->bed->addAccountMember($otherAccountId, $this->demoUser->getId(), AccountRoleEnum::Admin);

        $this->requestJson(
            $this->client,
            'PUT',
            '/api/accounts/'.$otherAccountId,
            (new AccountUpdateModel(new AccountNameVo('Hacked')))->toArray(),
            server: $this->demoAuthorizedServer(),
        );

        self::assertSame(Response::HTTP_FORBIDDEN, $this->client->getResponse()->getStatusCode());
        self::assertSame(ErrorCodeEnum::UnauthorizedAccountAccess, $this->decodeErrorModel($this->client)->codeId);
    }

    public function testUpdateAccountFromAccountlessTokenReturnsAccountRequired(): void
    {
        $this->createAccountlessAuthenticatedClient('accountless-update@example.com');
        $accountId = $this->bed->createOwnedAccount($this->demoUser, 'Owned');

        $this->requestJson(
            $this->client,
            'PUT',
            '/api/accounts/'.$accountId,
            (new AccountUpdateModel(new AccountNameVo('Hacked')))->toArray(),
            server: $this->demoAuthorizedServer(),
        );

        self::assertSame(Response::HTTP_FORBIDDEN, $this->client->getResponse()->getStatusCode());
        self::assertSame(ErrorCodeEnum::AccountRequired, $this->decodeErrorModel($this->client)->codeId);
        self::assertSame('Owned', $this->bed->accountRepository()->findById($accountId)?->name);
    }

    public function testUpdateAccountRejectsForeignAccountReturnsNotFound(): void
    {
        $this->createAuthenticatedClient();
        $other = $this->bed->createUser(email: 'foreign-owner@example.com');
        $foreignAccountId = $this->bed->createOwnedAccount($other, 'Foreign');

        $this->requestJson(
            $this->client,
            'PUT',
            '/api/accounts/'.$foreignAccountId,
            (new AccountUpdateModel(new AccountNameVo('Hacked')))->toArray(),
            server: $this->demoAuthorizedServer(),
        );

        self::assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode());
        self::assertSame(ErrorCodeEnum::AccountNotFound, $this->decodeErrorModel($this->client)->codeId);
    }

    public function testDeleteAccountReturnsNoContent(): void
    {
        $this->createAuthenticatedClient();
        $this->bed->addAccountMember($this->demoAccountId(), $this->createUser('member@example.com')->getId());
        $oldToken = $this->token;

        $this->client->request(
            'DELETE',
            '/api/accounts/'.$this->demoAccountId(),
            server: $this->demoAuthorizedServer(),
        );

        self::assertSame(Response::HTTP_NO_CONTENT, $this->client->getResponse()->getStatusCode());
        self::assertNull($this->bed->accountRepository()->findById($this->demoAccountId()));
        self::assertNull(
            $this->bed->accountRepository()->findActiveMembership($this->demoUser->getId(), $this->demoAccountId()),
        );
        self::assertNull($this->bed->findNotificationPreferences($this->demoUser->getId(), $this->demoAccountId()));

        $this->client->request('GET', '/api/users', server: $this->authorizedServer($oldToken));
        self::assertSame(Response::HTTP_UNAUTHORIZED, $this->client->getResponse()->getStatusCode());
        self::assertSame(ErrorCodeEnum::InvalidCredentials, $this->decodeErrorModel($this->client)->codeId);
    }

    public function testDeleteAccountByNonOwnerReturnsForbidden(): void
    {
        $this->createAuthenticatedClient();
        $other = $this->bed->createUser(email: 'owner2@example.com');
        $otherAccountId = $this->bed->createOwnedAccount($other, 'Other');
        $this->bed->addAccountMember($otherAccountId, $this->demoUser->getId(), AccountRoleEnum::Member);

        $this->client->request(
            'DELETE',
            '/api/accounts/'.$otherAccountId,
            server: $this->demoAuthorizedServer(),
        );

        self::assertSame(Response::HTTP_FORBIDDEN, $this->client->getResponse()->getStatusCode());
        self::assertSame(ErrorCodeEnum::UnauthorizedAccountAccess, $this->decodeErrorModel($this->client)->codeId);
        self::assertNotNull($this->bed->accountRepository()->findById($otherAccountId));
    }

    public function testDeleteAccountFromAccountlessTokenReturnsAccountRequired(): void
    {
        $this->createAccountlessAuthenticatedClient('accountless-delete@example.com');
        $accountId = $this->bed->createOwnedAccount($this->demoUser, 'Owned');

        $this->client->request(
            'DELETE',
            '/api/accounts/'.$accountId,
            server: $this->demoAuthorizedServer(),
        );

        self::assertSame(Response::HTTP_FORBIDDEN, $this->client->getResponse()->getStatusCode());
        self::assertSame(ErrorCodeEnum::AccountRequired, $this->decodeErrorModel($this->client)->codeId);
        self::assertNotNull($this->bed->accountRepository()->findById($accountId));
    }

    public function testAddMemberReturnsCreated(): void
    {
        $this->createAuthenticatedClient();
        $member = $this->createUser('new-member@example.com');

        $this->requestJson(
            $this->client,
            'POST',
            '/api/accounts/'.$this->demoAccountId().'/members',
            (new AccountMemberAddModel(new EmailVo('new-member@example.com'), AccountRoleEnum::Admin))->toArray(),
            server: $this->demoAuthorizedServer(),
        );

        self::assertSame(Response::HTTP_CREATED, $this->client->getResponse()->getStatusCode());
        $view = $this->decodeModel($this->client, AccountMemberViewModel::class);
        self::assertSame($member->getId(), $view->userId);
        self::assertSame('new-member@example.com', $view->email);
        self::assertSame(AccountRoleEnum::Admin, $view->role);

        $membership = $this->bed->accountRepository()->findActiveMembership($member->getId(), $this->demoAccountId());
        self::assertNotNull($membership);
        self::assertSame(AccountRoleEnum::Admin, $membership->role);
        self::assertNotNull($this->bed->findNotificationPreferences($member->getId(), $this->demoAccountId()));

        $this->requestJson(
            $this->client,
            'POST',
            '/api/accounts/'.$this->demoAccountId().'/members',
            (new AccountMemberAddModel(new EmailVo('new-member@example.com')))->toArray(),
            server: $this->demoAuthorizedServer(),
        );
        self::assertSame(Response::HTTP_CONFLICT, $this->client->getResponse()->getStatusCode());
        self::assertSame(ErrorCodeEnum::AccountMemberAlreadyExists, $this->decodeErrorModel($this->client)->codeId);
    }

    public function testAddMemberRejectsUnknownUserAndOwnerRole(): void
    {
        $this->createAuthenticatedClient();

        $this->requestJson(
            $this->client,
            'POST',
            '/api/accounts/'.$this->demoAccountId().'/members',
            (new AccountMemberAddModel(new EmailVo('missing@example.com')))->toArray(),
            server: $this->demoAuthorizedServer(),
        );
        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->client->getResponse()->getStatusCode());
        self::assertSame(ErrorCodeEnum::UserNotFound, $this->decodeErrorModel($this->client)->codeId);

        $this->requestJson(
            $this->client,
            'POST',
            '/api/accounts/'.$this->demoAccountId().'/members',
            ['email' => 'someone@example.com', 'role' => 'owner'],
            server: $this->demoAuthorizedServer(),
        );
        self::assertSame(Response::HTTP_BAD_REQUEST, $this->client->getResponse()->getStatusCode());
        self::assertSame(ErrorCodeEnum::ValidationError, $this->decodeErrorModel($this->client)->codeId);
    }

    public function testMemberCannotManageMembersReturnsForbidden(): void
    {
        $this->createAuthenticatedClient();
        $member = $this->createUser('plain-member@example.com');
        $this->bed->addAccountMember($this->demoAccountId(), $member->getId(), AccountRoleEnum::Member);
        $this->bed->run(function () use ($member): void {
            $this->bed->userRepository()->updateLastAccountId($member->getId(), $this->demoAccountId());
        });
        $token = $this->loginAccount($member->getEmail()->toString(), $this->demoAccountId());
        $target = $this->createUser('target@example.com');
        $this->bed->addAccountMember($this->demoAccountId(), $target->getId(), AccountRoleEnum::Member);

        $this->requestJson(
            $this->client,
            'POST',
            '/api/accounts/'.$this->demoAccountId().'/members',
            (new AccountMemberAddModel(new EmailVo('another@example.com')))->toArray(),
            server: $this->authorizedServer($token),
        );

        self::assertSame(Response::HTTP_FORBIDDEN, $this->client->getResponse()->getStatusCode());
        self::assertSame(ErrorCodeEnum::UnauthorizedAccountAccess, $this->decodeErrorModel($this->client)->codeId);
    }

    public function testRemoveAdminMemberReturnsNoContent(): void
    {
        $this->client = $this->createClientAndResetDatabase();
        $owner = $this->bed->createUser(email: 'owner@example.com', password: 'secret123');
        $accountId = $this->bed->createOwnedAccount($owner);
        $adminA = $this->bed->createUser(email: 'admin-a@example.com', password: 'secret123');
        $adminB = $this->bed->createUser(email: 'admin-b@example.com', password: 'secret123');
        $this->bed->addAccountMember($accountId, $adminA->getId(), AccountRoleEnum::Admin);
        $this->bed->addAccountMember($accountId, $adminB->getId(), AccountRoleEnum::Admin);
        $this->bed->run(function () use ($adminA, $adminB, $accountId): void {
            $this->bed->userRepository()->updateLastAccountId($adminA->getId(), $accountId);
            $this->bed->userRepository()->updateLastAccountId($adminB->getId(), $accountId);
        });
        $this->createPreferences($adminA->getId(), $accountId);
        $this->createPreferences($adminB->getId(), $accountId);
        $adminBLoginToken = $this->loginAccount('admin-b@example.com', $accountId);
        $adminBRefreshHash = hash('sha256', 'admin-b-refresh-token');
        $this->bed->run(fn () => $this->bed->refreshTokenRepository()->save(RefreshTokenModel::create(
            userId: $adminB->getId(),
            accountId: $accountId,
            tokenHash: $adminBRefreshHash,
            familyId: UidUtils::generateString(),
            expiresAt: new DateTimeImmutable('+1 hour'),
        )));
        $token = $this->loginAccount('admin-a@example.com', $accountId);

        $this->client->request(
            'DELETE',
            '/api/accounts/'.$accountId.'/members/'.$adminB->getId(),
            server: $this->authorizedServer($token),
        );

        self::assertSame(Response::HTTP_NO_CONTENT, $this->client->getResponse()->getStatusCode());
        $this->bed->clear();
        self::assertNull($this->bed->accountRepository()->findActiveMembership($adminB->getId(), $accountId));
        self::assertNull($this->bed->findNotificationPreferences($adminB->getId(), $accountId));
        self::assertNull($this->bed->findUserById($adminB->getId())?->lastAccountId);
        self::assertNull($this->bed->refreshTokenRepository()->findByHash($adminBRefreshHash));

        $this->client->request('GET', '/api/users', server: $this->authorizedServer($adminBLoginToken));
        self::assertSame(Response::HTTP_UNAUTHORIZED, $this->client->getResponse()->getStatusCode());
        self::assertSame(ErrorCodeEnum::InvalidCredentials, $this->decodeErrorModel($this->client)->codeId);
    }

    public function testRemoveOwnerReturnsUnprocessableEntity(): void
    {
        $this->client = $this->createClientAndResetDatabase();
        $owner = $this->bed->createUser(email: 'owner@example.com', password: 'secret123');
        $accountId = $this->bed->createOwnedAccount($owner);
        $admin = $this->bed->createUser(email: 'admin@example.com', password: 'secret123');
        $this->bed->addAccountMember($accountId, $admin->getId(), AccountRoleEnum::Admin);
        $this->bed->run(function () use ($admin, $accountId): void {
            $this->bed->userRepository()->updateLastAccountId($admin->getId(), $accountId);
        });
        $token = $this->loginAccount('admin@example.com', $accountId);

        $this->client->request(
            'DELETE',
            '/api/accounts/'.$accountId.'/members/'.$owner->getId(),
            server: $this->authorizedServer($token),
        );

        self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->client->getResponse()->getStatusCode());
        self::assertSame(
            ErrorCodeEnum::AccountOwnerCannotBeRemoved,
            $this->decodeErrorModel($this->client)->codeId,
        );
        self::assertNotNull($this->bed->accountRepository()->findActiveMembership($owner->getId(), $accountId));
    }

    public function testRemoveMissingMemberReturnsNotFound(): void
    {
        $this->createAuthenticatedClient();

        $this->client->request(
            'DELETE',
            '/api/accounts/'.$this->demoAccountId().'/members/00000000-0000-7000-8000-000000000001',
            server: $this->demoAuthorizedServer(),
        );

        self::assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode());
        self::assertSame(ErrorCodeEnum::AccountMemberNotFound, $this->decodeErrorModel($this->client)->codeId);
    }

    private function createPreferences(string $userId, string $accountId): void
    {
        $this->bed->run(fn () => $this->bed->notificationPreferenceRepository()->save(
            NotificationPreferencesModel::default($userId, $accountId),
        ));
    }

    private function loginAccount(string $email, ?string $accountId = null): string
    {
        $this->requestJson($this->client, 'POST', '/api/auth/login', (new UserLoginModel(
            email: new EmailVo($email),
            password: 'secret123',
            accountId: $accountId,
        ))->toArray());
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());

        return $this->decodeModel($this->client, UserLoginSuccessModel::class)->token;
    }
}
