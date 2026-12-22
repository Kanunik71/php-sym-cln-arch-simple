<?php

declare(strict_types=1);

namespace App\Tests\Infrastructure\Logging;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;

final class MonologConfigTest extends TestCase
{
    public function testDeclaresCommandChannelWithAlwaysOnProdHandler(): void
    {
        $config = $this->config();
        $monolog = $config['monolog'] ?? null;
        self::assertIsArray($monolog);
        $channels = $monolog['channels'] ?? null;
        self::assertIsArray($channels);
        self::assertContains('command', $channels);
        self::assertContains('db', $channels);

        $command = $this->handler('when@prod', 'command');
        self::assertSame('rotating_file', $command['type'] ?? null);
        self::assertSame('%kernel.logs_dir%/%kernel.environment%.command.log', $command['path'] ?? null);
        self::assertSame(14, $command['max_files'] ?? null);
        self::assertSame('info', $command['level'] ?? null);
        self::assertSame('monolog.formatter.json', $command['formatter'] ?? null);
        self::assertSame(['command'], $command['channels'] ?? null);
    }

    public function testDeclaresDbChannelWithAlwaysOnProdHandler(): void
    {
        $db = $this->handler('when@prod', 'db');
        self::assertSame('rotating_file', $db['type'] ?? null);
        self::assertSame('%kernel.logs_dir%/%kernel.environment%.db.log', $db['path'] ?? null);
        self::assertSame(14, $db['max_files'] ?? null);
        self::assertSame('warning', $db['level'] ?? null);
        self::assertSame('monolog.formatter.json', $db['formatter'] ?? null);
        self::assertSame(['db'], $db['channels'] ?? null);
    }

    public function testCommandChannelIsExcludedFromErrorAlertAndDevConsoleHandlers(): void
    {
        $prodMain = $this->handler('when@prod', 'main');
        self::assertSame(['!event', '!command', '!db'], $prodMain['channels'] ?? null);

        $testMain = $this->handler('when@test', 'main');
        self::assertSame(['!event', '!command', '!db'], $testMain['channels'] ?? null);

        $devConsole = $this->handler('when@dev', 'console');
        self::assertSame(['!event', '!doctrine', '!console', '!command', '!db'], $devConsole['channels'] ?? null);
    }

    public function testProdErrorAlertChainIsPreserved(): void
    {
        $prod = $this->handlers('when@prod');

        foreach (['main', 'grouped', 'file', 'errors', 'deduplicated', 'mail'] as $handler) {
            self::assertArrayHasKey($handler, $prod);
        }

        self::assertSame('fingers_crossed', $this->handler('when@prod', 'main')['type'] ?? null);
        self::assertSame('error', $this->handler('when@prod', 'main')['action_level'] ?? null);
        self::assertSame('grouped', $this->handler('when@prod', 'main')['handler'] ?? null);
        self::assertSame(['file', 'errors'], $this->handler('when@prod', 'grouped')['members'] ?? null);
        self::assertSame('filter', $this->handler('when@prod', 'errors')['type'] ?? null);
        self::assertSame('deduplicated', $this->handler('when@prod', 'errors')['handler'] ?? null);
        self::assertSame('error', $this->handler('when@prod', 'mail')['level'] ?? null);
    }

    /**
     * @return array<mixed>
     */
    private function handler(string $env, string $name): array
    {
        $handlers = $this->handlers($env);
        self::assertArrayHasKey($name, $handlers);

        $handler = $handlers[$name];
        self::assertIsArray($handler);

        return $handler;
    }

    /**
     * @return array<mixed>
     */
    private function config(): array
    {
        $parsed = Yaml::parseFile(__DIR__.'/../../../config/packages/monolog.yaml');
        self::assertIsArray($parsed);

        return $parsed;
    }

    /**
     * @return array<mixed>
     */
    private function handlers(string $env): array
    {
        $config = $this->config();
        $envConfig = $config[$env] ?? null;
        self::assertIsArray($envConfig);

        $monolog = $envConfig['monolog'] ?? null;
        self::assertIsArray($monolog);

        $handlers = $monolog['handlers'] ?? null;
        self::assertIsArray($handlers);

        return $handlers;
    }
}
