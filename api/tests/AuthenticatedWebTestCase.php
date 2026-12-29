<?php

declare(strict_types=1);

namespace App\Tests;

use App\Application\Model\User\Read\UserLoginSuccessModel;
use App\Application\Model\User\UserModel;
use App\Tests\Support\TestBed;
use DateTimeImmutable;
use LogicException;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Component\HttpFoundation\Response;

abstract class AuthenticatedWebTestCase extends DatabaseWebTestCase
{
    protected KernelBrowser $client;

    protected UserModel $demoUser;

    protected string $token;

    protected string $accountId;

    protected function createAuthenticatedClient(
        ?string $email = null,
        ?string $password = null,
        ?string $fname = null,
        ?string $lname = null,
    ): KernelBrowser {
        $this->client = $this->createClientAndResetDatabase();

        $password ??= TestBed::DEMO_PASSWORD;
        $this->demoUser = $this->bed->seedDefaultUser(
            email: $email,
            password: $password,
            fname: $fname,
            lname: $lname,
        );
        $this->accountId = $this->demoUser->lastAccountId
            ?? throw new LogicException('Default demo user must have an owned account.');
        $this->token = $this->loginAs($this->demoUser->getEmail()->toString(), $password);

        return $this->client;
    }

    protected function demoAccountId(): string
    {
        return $this->accountId;
    }

    /**
     * Creates a user without any account membership and logs in with an
     * accountless token (no ROLE_ACCOUNT).
     */
    protected function createAccountlessAuthenticatedClient(
        string $email = 'accountless@example.com',
        string $password = TestBed::DEMO_PASSWORD,
    ): KernelBrowser {
        $this->client = $this->createClientAndResetDatabase();
        $this->demoUser = $this->bed->createUser(
            email: $email,
            password: $password,
            fname: 'Accountless',
            lname: 'User',
        );
        $this->accountId = '';
        $this->token = $this->loginAs($email, $password);

        return $this->client;
    }

    /** @return array<string, string> */
    protected function demoAuthorizedServer(): array
    {
        return $this->authorizedServer($this->token);
    }

    protected function relativePath(string $url): string
    {
        $parts = parse_url($url);
        self::assertIsArray($parts);
        self::assertIsString($parts['path'] ?? null);

        return $parts['path'].(isset($parts['query']) ? '?'.$parts['query'] : '');
    }

    protected function createUser(
        string $email,
        string $password = TestBed::DEMO_PASSWORD,
        ?string $fname = null,
        ?string $lname = null,
        ?string $city = null,
        ?DateTimeImmutable $createdAt = null,
    ): UserModel {
        return $this->bed->createUser(
            email: $email,
            password: $password,
            fname: $fname,
            lname: $lname,
            city: $city,
            createdAt: $createdAt,
        );
    }

    protected function loginAs(
        string $email,
        string $password = TestBed::DEMO_PASSWORD,
        ?string $accountId = null,
    ): string {
        $payload = [
            'email' => $email,
            'password' => $password,
        ];

        if ($accountId !== null) {
            $payload['accountId'] = $accountId;
        }

        $this->requestRawJson($this->client, 'POST', '/api/auth/login', $payload);
        self::assertSame(Response::HTTP_OK, $this->client->getResponse()->getStatusCode());

        return $this->decodeModel($this->client, UserLoginSuccessModel::class)->token;
    }
}
