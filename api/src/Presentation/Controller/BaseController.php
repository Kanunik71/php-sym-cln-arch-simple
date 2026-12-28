<?php

declare(strict_types=1);

namespace App\Presentation\Controller;

use App\Application\Exception\Account\AccountContextRequiredException;
use App\Application\Exception\MalformedRequestException;
use App\Application\Port\Security\AccountAwareUserInterface;
use App\Application\Utils\Wire\InputAssertUtils;
use InvalidArgumentException;
use LogicException;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Security\Core\User\UserInterface;

abstract class BaseController extends AbstractController
{
    protected function getCurrentUserId(): string
    {
        $user = $this->getUser();

        if (!$user instanceof UserInterface) {
            throw new LogicException('Authenticated user is missing.');
        }

        return $user->getUserIdentifier();
    }

    protected function getCurrentAccountId(): string
    {
        $user = $this->getUser();

        if (!$user instanceof UserInterface || !$user instanceof AccountAwareUserInterface) {
            throw new LogicException('Authenticated user is missing.');
        }

        $accountId = $user->getAccountId();

        if ($accountId === null || $accountId === '') {
            throw AccountContextRequiredException::create();
        }

        return $accountId;
    }

    /**
     * Runs a request deserializer, turning a parse failure into a `400`.
     *
     * @template T
     *
     * @param callable(): T $factory
     *
     * @return T
     */
    protected function parse(callable $factory): mixed
    {
        try {
            return $factory();
        } catch (InvalidArgumentException $exception) {
            throw new MalformedRequestException($exception->getMessage(), $exception);
        }
    }

    /** @return array<string, mixed> */
    protected function requestPayload(Request $request): array
    {
        $data = json_decode($request->getContent(), true);

        if (!is_array($data)) {
            throw new InvalidArgumentException('Invalid JSON payload.');
        }

        return InputAssertUtils::stringKeyedArray($data, 'payload');
    }
}
