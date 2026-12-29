<?php

declare(strict_types=1);

namespace App\Tests\Integration\User;

use App\Application\Exception\ErrorCodeEnum;
use App\Application\Model\User\Action\UserLoginModel;
use App\Application\Model\User\Action\UserRefreshModel;
use App\Application\Model\User\Action\UserUpdateModel;
use App\Application\Model\User\Read\UserLoginSuccessModel;
use App\Application\Model\User\Read\UserPageModel;
use App\Application\Model\User\Read\UserViewModel;
use App\Application\Model\User\UserLocationModel;
use App\Shared\Utils\UidUtils;
use App\Tests\AuthenticatedWebTestCase;
use Symfony\Component\HttpFoundation\Response;

/** Presentation: HTTP status + error codeId. Use-case — Application Command/Query + TestBed. */
final class UserControllerTest extends AuthenticatedWebTestCase
{
    public function testListUsersReturnsOk(): void
    {
        $this->createAuthenticatedClient();

        $this->client->request('GET', '/api/users', server: $this->demoAuthorizedServer());

        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
    }

    public function testGetUserReturnsOk(): void
    {
        $this->createAuthenticatedClient();

        $this->client->request(
            'GET',
            '/api/users/'.$this->demoUser->getId(),
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
    }

    public function testGetUnknownUserReturnsNotFound(): void
    {
        $this->createAuthenticatedClient();

        $this->client->request(
            'GET',
            '/api/users/'.UidUtils::nil(),
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::UserNotFound, $this->decodeErrorModel($this->client)->codeId);
    }

    public function testUsersRequireAuthentication(): void
    {
        $client = $this->createClientAndResetDatabase();

        $client->request('GET', '/api/users');

        $this->assertSame(Response::HTTP_UNAUTHORIZED, $client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::InvalidCredentials, $this->decodeErrorModel($client)->codeId);
    }

    public function testInvalidTokenReturnsErrorModel(): void
    {
        $client = $this->createClientAndResetDatabase();

        $client->request('GET', '/api/users', server: ['HTTP_AUTHORIZATION' => 'Bearer not-a-jwt']);

        $this->assertSame(Response::HTTP_UNAUTHORIZED, $client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::InvalidCredentials, $this->decodeErrorModel($client)->codeId);
    }

    public function testListRejectsInvalidPerPage(): void
    {
        $this->createAuthenticatedClient();

        $this->client->request('GET', '/api/users?perPage=0', server: $this->demoAuthorizedServer());

        $this->assertSame(Response::HTTP_BAD_REQUEST, $this->client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::ValidationError, $this->decodeErrorModel($this->client)->codeId);
    }

    public function testUpdateUserReturnsOk(): void
    {
        $this->createAuthenticatedClient();

        $this->requestJson(
            $this->client,
            'PUT',
            '/api/users/'.$this->demoUser->getId(),
            (new UserUpdateModel(
                fname: 'Jane',
                lname: 'Smith',
                location: new UserLocationModel(city: 'Berlin'),
                avatarFileId: $this->demoUser->getAvatarFileId(),
            ))->toArray(),
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
    }

    public function testCannotUpdateAnotherUser(): void
    {
        $this->createAuthenticatedClient();
        $otherUser = $this->createUser(email: 'other@example.com');

        $this->requestJson(
            $this->client,
            'PUT',
            '/api/users/'.$otherUser->getId(),
            (new UserUpdateModel(
                fname: 'Hacked',
                lname: $otherUser->getLname(),
                avatarFileId: $otherUser->getAvatarFileId(),
            ))->toArray(),
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_FORBIDDEN, $this->client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::UnauthorizedUserAccess, $this->decodeErrorModel($this->client)->codeId);
    }

    public function testUpdateIgnoresEmailField(): void
    {
        $this->createAuthenticatedClient();
        $this->createUser(email: 'taken@example.com');

        $this->requestJson(
            $this->client,
            'PUT',
            '/api/users/'.$this->demoUser->getId(),
            [
                ...(new UserUpdateModel(
                    fname: $this->demoUser->getFname(),
                    lname: $this->demoUser->getLname(),
                    avatarFileId: $this->demoUser->getAvatarFileId(),
                ))->toArray(),
                'email' => 'taken@example.com',
            ],
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        $updated = $this->decodeModel($this->client, UserViewModel::class);
        $this->assertSame($this->demoUser->getEmail()->toString(), $updated->email);
    }

    public function testCanUpdatePasswordAndLogin(): void
    {
        $this->createAuthenticatedClient();

        $this->requestJson(
            $this->client,
            'PUT',
            '/api/users/'.$this->demoUser->getId(),
            (new UserUpdateModel(
                fname: $this->demoUser->getFname(),
                lname: $this->demoUser->getLname(),
                password: 'new-secret123',
                avatarFileId: $this->demoUser->getAvatarFileId(),
            ))->toArray(),
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());

        $this->requestJson(
            $this->client,
            'POST',
            '/api/auth/login',
            (new UserLoginModel(
                email: $this->demoUser->getEmail(),
                password: 'new-secret123',
            ))->toArray(),
        );

        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
    }

    public function testPasswordChangeRevokesRefreshTokens(): void
    {
        $this->createAuthenticatedClient();

        $this->requestJson(
            $this->client,
            'POST',
            '/api/auth/login',
            (new UserLoginModel(
                email: $this->demoUser->getEmail(),
                password: 'secret123',
            ))->toArray(),
        );
        $login = $this->decodeModel($this->client, UserLoginSuccessModel::class);

        $this->requestJson(
            $this->client,
            'PUT',
            '/api/users/'.$this->demoUser->getId(),
            (new UserUpdateModel(
                fname: $this->demoUser->getFname(),
                lname: $this->demoUser->getLname(),
                password: 'new-secret123',
                avatarFileId: $this->demoUser->getAvatarFileId(),
            ))->toArray(),
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());

        $this->requestJson(
            $this->client,
            'POST',
            '/api/auth/refresh',
            (new UserRefreshModel(refreshToken: $login->refreshToken))->toArray(),
        );

        $this->assertSame(Response::HTTP_UNAUTHORIZED, $this->client->getResponse()->getStatusCode());
        $this->assertSame(
            ErrorCodeEnum::InvalidRefreshToken,
            $this->decodeErrorModel($this->client)->codeId,
        );
    }

    public function testUpdateRejectsShortPassword(): void
    {
        $this->createAuthenticatedClient();

        $this->requestJson(
            $this->client,
            'PUT',
            '/api/users/'.$this->demoUser->getId(),
            (new UserUpdateModel(
                fname: $this->demoUser->getFname(),
                lname: $this->demoUser->getLname(),
                password: '12345',
                avatarFileId: $this->demoUser->getAvatarFileId(),
            ))->toArray(),
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::ValidationError, $this->decodeErrorModel($this->client)->codeId);
    }

    public function testUpdateWithUnknownAvatarFileReturnsUnprocessableEntity(): void
    {
        $this->createAuthenticatedClient();

        $this->requestJson(
            $this->client,
            'PUT',
            '/api/users/'.$this->demoUser->getId(),
            (new UserUpdateModel(
                fname: $this->demoUser->getFname(),
                lname: $this->demoUser->getLname(),
                avatarFileId: UidUtils::nil(),
            ))->toArray(),
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::FileNotFound, $this->decodeErrorModel($this->client)->codeId);
    }

    public function testUpdateWithForeignAvatarFileReturnsUnprocessableEntity(): void
    {
        $this->createAuthenticatedClient();
        $otherUser = $this->createUser(email: 'other@example.com');
        $foreignFile = $this->bed->uploadTmpImage($this->demoAccountId(), $otherUser->getId());

        $this->requestJson(
            $this->client,
            'PUT',
            '/api/users/'.$this->demoUser->getId(),
            (new UserUpdateModel(
                fname: $this->demoUser->getFname(),
                lname: $this->demoUser->getLname(),
                avatarFileId: $foreignFile->id,
            ))->toArray(),
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $this->client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::UnauthorizedFileAccess, $this->decodeErrorModel($this->client)->codeId);
    }

    public function testDeleteUserReturnsNoContent(): void
    {
        $this->createAuthenticatedClient();

        $this->client->request(
            'DELETE',
            '/api/users/'.$this->demoUser->getId(),
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_NO_CONTENT, $this->client->getResponse()->getStatusCode());
    }

    public function testCannotDeleteAnotherUser(): void
    {
        $this->createAuthenticatedClient();
        $otherUser = $this->createUser(email: 'other@example.com');

        $this->client->request(
            'DELETE',
            '/api/users/'.$otherUser->getId(),
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_FORBIDDEN, $this->client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::UnauthorizedUserAccess, $this->decodeErrorModel($this->client)->codeId);
    }

    public function testQueryUsersReturnsOk(): void
    {
        $this->createAuthenticatedClient();

        $this->client->request(
            'GET',
            '/api/users/query',
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
    }

    public function testQueryLikeIsCaseInsensitive(): void
    {
        $this->createAuthenticatedClient(fname: 'Demo');
        $this->createUser(email: 'case-check@example.com', fname: 'Other');

        $this->client->request(
            'GET',
            '/api/users/query?'.http_build_query([
                'filter' => ['fname' => ['like' => 'DEMO']],
            ]),
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());

        $page = $this->decodeModel($this->client, UserPageModel::class);
        self::assertSame(1, $page->total);
        self::assertCount(1, $page->items);
        self::assertSame($this->demoUser->getId(), $page->items[0]->id);
    }

    public function testQueryInvalidFilterReturnsBadRequest(): void
    {
        $this->createAuthenticatedClient();

        $this->client->request(
            'GET',
            '/api/users/query?'.http_build_query([
                'filter' => ['password' => ['eq' => 'secret']],
            ]),
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_BAD_REQUEST, $this->client->getResponse()->getStatusCode());
    }

    public function testQueryRejectsTaskIdFilterReturnsBadRequest(): void
    {
        $this->createAuthenticatedClient();

        $this->client->request(
            'GET',
            '/api/users/query?'.http_build_query([
                'filter' => ['taskId' => ['eq' => UidUtils::generateString()]],
            ]),
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_BAD_REQUEST, $this->client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::ValidationError, $this->decodeErrorModel($this->client)->codeId);
    }

    public function testQueryRejectsUnknownSortFieldReturnsBadRequest(): void
    {
        $this->createAuthenticatedClient();

        $this->client->request(
            'GET',
            '/api/users/query?'.http_build_query([
                'sort' => 'taskId',
            ]),
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_BAD_REQUEST, $this->client->getResponse()->getStatusCode());
        $this->assertSame(ErrorCodeEnum::ValidationError, $this->decodeErrorModel($this->client)->codeId);
    }

    public function testQueryMetaReturnsOk(): void
    {
        $this->createAuthenticatedClient();

        $this->client->request(
            'GET',
            '/api/users/query/meta',
            server: $this->demoAuthorizedServer(),
        );

        $this->assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());

        /** @var array<string, mixed> $payload */
        $payload = json_decode($this->client->getResponse()->getContent() ?: '', true, flags: JSON_THROW_ON_ERROR);
        self::assertArrayHasKey('filters', $payload);
        self::assertArrayHasKey('sortFields', $payload);
        self::assertArrayHasKey('defaultSort', $payload);
        self::assertArrayHasKey('pagination', $payload);

        /** @var list<array{field: string}> $filters */
        $filters = $payload['filters'];
        self::assertSame(
            ['email', 'fname', 'lname', 'city', 'createdAt'],
            array_map(static fn (array $filter): string => $filter['field'], $filters),
        );
    }

    public function testListOnlyCurrentAccountMembers(): void
    {
        $this->createAuthenticatedClient();
        $member = $this->createUser(email: 'member@example.com');
        $this->bed->addAccountMember($this->accountId, $member->getId());
        $this->createUser(email: 'outsider@example.com');

        $this->client->request('GET', '/api/users', server: $this->demoAuthorizedServer());

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        $page = $this->decodeModel($this->client, UserPageModel::class);
        self::assertSame(2, $page->total);
        $emails = array_map(static fn (UserViewModel $user): string => $user->email, $page->items);
        self::assertContains($this->demoUser->getEmail()->toString(), $emails);
        self::assertContains('member@example.com', $emails);
        self::assertNotContains('outsider@example.com', $emails);
    }

    public function testUpdateWithAvatarFromAnotherOwnAccountSucceeds(): void
    {
        $this->createAuthenticatedClient();
        $otherAccountId = $this->bed->createAccountFor($this->demoUser->getId(), 'Other');
        $file = $this->bed->uploadTmpImage($otherAccountId, $this->demoUser->getId());

        $this->requestJson(
            $this->client,
            'PUT',
            '/api/users/'.$this->demoUser->getId(),
            (new UserUpdateModel(
                fname: $this->demoUser->getFname(),
                lname: $this->demoUser->getLname(),
                avatarFileId: $file->id,
            ))->toArray(),
            server: $this->demoAuthorizedServer(),
        );

        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        $this->bed->clear();
        self::assertSame($file->id, $this->bed->findUserById($this->demoUser->getId())?->avatarFileId);
    }

    public function testAvatarVisibleAcrossAccounts(): void
    {
        $this->createAuthenticatedClient();
        $accountA = $this->demoAccountId();
        $accountB = $this->bed->createAccountFor($this->demoUser->getId(), 'B');
        $file = $this->bed->uploadTmpImage($accountA, $this->demoUser->getId());

        $this->requestJson(
            $this->client,
            'PUT',
            '/api/users/'.$this->demoUser->getId(),
            (new UserUpdateModel(
                fname: $this->demoUser->getFname(),
                lname: $this->demoUser->getLname(),
                avatarFileId: $file->id,
            ))->toArray(),
            server: $this->demoAuthorizedServer(),
        );
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());

        $this->requestJson(
            $this->client,
            'POST',
            '/api/auth/login',
            (new UserLoginModel(
                email: $this->demoUser->getEmail(),
                password: 'secret123',
                accountId: $accountB,
            ))->toArray(),
        );
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());
        $tokenB = $this->decodeModel($this->client, UserLoginSuccessModel::class)->token;

        $this->client->request(
            'GET',
            '/api/users/'.$this->demoUser->getId(),
            server: $this->authorizedServer($tokenB),
        );
        self::assertTrue($this->client->getResponse()->isSuccessful());
        $profileB = $this->decodeModel($this->client, UserViewModel::class);
        $avatarB = $profileB->avatar;
        self::assertNotNull($avatarB);
        self::assertSame($file->id, $avatarB->id);
        self::assertNotSame('', $avatarB->url);

        $this->client->request(
            'DELETE',
            '/api/accounts/'.$accountA,
            server: $this->authorizedServer($tokenB),
        );
        self::assertSame(Response::HTTP_NO_CONTENT, $this->client->getResponse()->getStatusCode());

        $this->bed->clear();
        self::assertNotNull($this->bed->findFileById($file->id));

        $this->client->request(
            'GET',
            '/api/users/'.$this->demoUser->getId(),
            server: $this->authorizedServer($tokenB),
        );
        self::assertTrue($this->client->getResponse()->isSuccessful());
        $profileAfterDelete = $this->decodeModel($this->client, UserViewModel::class);
        self::assertSame($file->id, $profileAfterDelete->avatar?->id);
    }

    public function testProfileWithMissingAvatarFileReturnsOkAndDownloadNotFound(): void
    {
        $this->createAuthenticatedClient();
        $file = $this->bed->uploadTmpImage($this->demoAccountId(), $this->demoUser->getId());

        $this->requestJson(
            $this->client,
            'PUT',
            '/api/users/'.$this->demoUser->getId(),
            (new UserUpdateModel(
                fname: $this->demoUser->getFname(),
                lname: $this->demoUser->getLname(),
                avatarFileId: $file->id,
            ))->toArray(),
            server: $this->demoAuthorizedServer(),
        );
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());

        $this->bed->run(fn () => $this->bed->fileRepository()->delete($file));
        $this->bed->clear();

        $this->client->request(
            'GET',
            '/api/users/'.$this->demoUser->getId(),
            server: $this->demoAuthorizedServer(),
        );
        $this->assertTrue($this->client->getResponse()->isSuccessful());
        $profile = $this->decodeModel($this->client, UserViewModel::class);
        self::assertNotNull($profile->avatar);
        self::assertSame($file->id, $profile->avatar->id);

        $this->client->request('GET', $this->relativePath($profile->avatar->url));

        self::assertSame(Response::HTTP_NOT_FOUND, $this->client->getResponse()->getStatusCode());
        self::assertSame(ErrorCodeEnum::FileNotFound, $this->decodeErrorModel($this->client)->codeId);
    }

    public function testAccountlessTokenGetsAccountRequiredOnUsersRoutes(): void
    {
        $this->createAccountlessAuthenticatedClient();

        $this->client->request('GET', '/api/users', server: $this->demoAuthorizedServer());
        self::assertSame(Response::HTTP_FORBIDDEN, $this->client->getResponse()->getStatusCode());
        self::assertSame(ErrorCodeEnum::AccountRequired, $this->decodeErrorModel($this->client)->codeId);

        $this->client->request(
            'GET',
            '/api/users/'.$this->demoUser->getId(),
            server: $this->demoAuthorizedServer(),
        );
        self::assertSame(Response::HTTP_FORBIDDEN, $this->client->getResponse()->getStatusCode());
        self::assertSame(ErrorCodeEnum::AccountRequired, $this->decodeErrorModel($this->client)->codeId);

        $this->requestJson(
            $this->client,
            'PUT',
            '/api/users/'.$this->demoUser->getId(),
            (new UserUpdateModel(
                fname: 'Hacked',
                lname: null,
                avatarFileId: null,
            ))->toArray(),
            server: $this->demoAuthorizedServer(),
        );
        self::assertSame(Response::HTTP_FORBIDDEN, $this->client->getResponse()->getStatusCode());
        self::assertSame(ErrorCodeEnum::AccountRequired, $this->decodeErrorModel($this->client)->codeId);

        $this->client->request(
            'DELETE',
            '/api/users/'.$this->demoUser->getId(),
            server: $this->demoAuthorizedServer(),
        );
        self::assertSame(Response::HTTP_FORBIDDEN, $this->client->getResponse()->getStatusCode());
        self::assertSame(ErrorCodeEnum::AccountRequired, $this->decodeErrorModel($this->client)->codeId);
    }
}
