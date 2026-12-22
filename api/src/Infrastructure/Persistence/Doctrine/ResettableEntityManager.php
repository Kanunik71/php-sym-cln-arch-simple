<?php

declare(strict_types=1);

namespace App\Infrastructure\Persistence\Doctrine;

use Doctrine\Common\EventManager;
use Doctrine\ORM\Decorator\EntityManagerDecorator;
use Doctrine\ORM\EntityManager;

/**
 * EntityManager decorator that can replace a closed wrapped manager.
 *
 * Doctrine ORM closes the EntityManager when flush fails, so a retried unit of
 * work needs a fresh open manager on the same connection, configuration and
 * event manager.
 */
final class ResettableEntityManager extends EntityManagerDecorator
{
    public function reset(): void
    {
        $wrapped = $this->wrapped;
        $eventManager = $wrapped->getEventManager();

        $this->wrapped = new EntityManager(
            $wrapped->getConnection(),
            $wrapped->getConfiguration(),
            $eventManager instanceof EventManager ? $eventManager : null,
        );
    }
}
