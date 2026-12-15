<?php

declare(strict_types=1);

namespace App\Tests\Application;

use App\Application\Port\TransactionManagerInterface;
use LogicException;
use PHPUnit\Framework\TestCase;

/**
 * The Application entry boundary and the cross-layer dependency boundary.
 *
 * Use cases are `Action` and `Query`: they are called from a Controller and from
 * another Action/Query. Everything else under `Application/Service/**` is a Service
 * (a reusable step): it runs no Policy, builds no response Model, opens no
 * transaction, and is not called from a use case. Names of the other subfolders
 * (`Lifecycle`, `Auth`, `Common`, new ones) do not define a role — they are navigation.
 *
 * Jobs (Console, MessageHandler) enter a Service directly: they have no actor,
 * Policy, or response Model.
 *
 * A Policy reads no data: a use case loads it and passes facts to the Policy.
 *
 * `Presentation` does not import `Infrastructure`: identity arrives through
 * the Symfony `UserInterface` contract, not through `SecurityUser`.
 *
 * The single `flush` lives in `TransactionManagerInterface::run`: repositories
 * and link adapters only persist/remove. Outbox intents are written by use cases
 * and delivered only by the relay worker job (`app:outbox:relay`).
 */
final class ArchitectureTest extends TestCase
{
    private const SOURCE_ROOT = __DIR__.'/../../src';

    private const SERVICE_NAMESPACE = 'App\\Application\\Service\\';

    /**
     * Services entered by a job (Console / MessageHandler) that process data in
     * batches: the job unit opens one transaction per batch. A use case still
     * owns a single transaction.
     */
    private const JOB_UNIT_SERVICES = [
        'App\\Application\\Service\\File\\Lifecycle\\FileCleanupTmpService',
        'App\\Application\\Service\\Outbox\\OutboxRelayService',
        'App\\Application\\Service\\TaskGroup\\Lifecycle\\TaskGroupRecalculationService',
    ];

    /** Repository writes an entry point must wrap in a transaction. */
    private const MUTATION_PATTERNS = [
        '->save(',
        '->delete(',
        '->attach(',
        '->detach(',
        '->replace(',
        '->revoke',
    ];

    /** @var array<string, list<string>>|null */
    private static ?array $imports = null;

    /** @var array<string, string>|null */
    private static ?array $sources = null;

    public function testScanClassifiesUseCasesAndServices(): void
    {
        $classes = self::classes();

        $useCases = array_filter(array_keys($classes), self::isUseCase(...));
        $services = array_filter(array_keys($classes), self::isService(...));

        self::assertNotEmpty($useCases, 'No use case found: check Action/Query detection.');
        self::assertNotEmpty($services, 'No service found: check Service detection.');
    }

    public function testServiceDoesNotDependOnUseCase(): void
    {
        self::assertNoImports(
            from: self::isService(...),
            to: self::isUseCase(...),
            message: 'Service must not call a use case: orchestration belongs to Action/Query, Service is a reusable step.',
        );
    }

    public function testControllerEntersThroughUseCase(): void
    {
        self::assertNoImports(
            from: self::isController(...),
            to: self::isService(...),
            message: 'Controller must enter through Action/Query: Policy and response model are use-case concerns.',
        );
    }

    public function testJobEntersThroughService(): void
    {
        self::assertNoImports(
            from: self::isJobEntry(...),
            to: self::isUseCase(...),
            message: 'Console/MessageHandler must enter through a Service: a use case has a single entry (HTTP).',
        );
    }

    public function testCollaboratorsDoNotDependOnUseCase(): void
    {
        self::assertNoImports(
            from: self::isCollaborator(...),
            to: self::isUseCase(...),
            message: 'Policy/Mapper/Cache must not call a use case.',
        );
    }

    public function testPolicyDoesNotReadData(): void
    {
        self::assertNoImports(
            from: static fn (string $class): bool => str_starts_with($class, 'App\\Application\\Policy\\'),
            to: static fn (string $class): bool => str_starts_with($class, 'App\\Application\\Port\\')
                || str_starts_with($class, 'App\\Application\\Cache\\'),
            message: 'Policy must not read data: a use case loads it and passes facts to the Policy.',
        );
    }

    public function testApplicationDoesNotDependOnSymfonyMessenger(): void
    {
        self::assertNoImports(
            from: static fn (string $class): bool => str_starts_with($class, 'App\\Application\\'),
            to: static fn (string $class): bool => str_starts_with($class, 'Symfony\\Component\\Messenger\\'),
            message: 'Application must reach the message bus through Application\\Port\\Messaging\\MessageBusInterface, not Symfony Messenger.',
        );
    }

    public function testServiceDoesNotOpenTransactions(): void
    {
        self::assertNoImports(
            from: static fn (string $class): bool => self::isService($class)
                && !in_array($class, self::JOB_UNIT_SERVICES, true),
            to: static fn (string $class): bool => $class === TransactionManagerInterface::class,
            message: 'Transaction boundary belongs to the entry point: Service participates in a transaction, never opens one. A job-unit Service opens one transaction per batch.',
        );
    }

    public function testPresentationDoesNotDependOnInfrastructure(): void
    {
        self::assertNoImports(
            from: self::isPresentation(...),
            to: self::isInfrastructure(...),
            message: 'Presentation must not import Infrastructure: identity arrives through the Symfony UserInterface contract.',
        );
    }

    public function testApplicationDoesNotDependOnDoctrine(): void
    {
        self::assertNoImports(
            from: static fn (string $class): bool => str_starts_with($class, 'App\\Application\\'),
            to: static fn (string $class): bool => str_starts_with($class, 'Doctrine\\'),
            message: 'Application must not import Doctrine: persistence stays behind Port/Infrastructure.',
        );
    }

    public function testWriteUseCaseOwnsItsTransaction(): void
    {
        $violations = [];

        foreach (self::sources() as $class => $source) {
            if (!self::isUseCase($class) || !self::mutatesRepository($source)) {
                continue;
            }

            if (!str_contains($source, 'TransactionManagerInterface')) {
                $violations[] = $class;
            }
        }

        self::assertSame(
            [],
            $violations,
            'A use case that writes must own its transaction: inject TransactionManagerInterface and wrap the writes in run().',
        );
    }

    public function testOnlyOutboxRelayDispatchesMessages(): void
    {
        $allowed = [
            'App\\Application\\Service\\Outbox\\OutboxRelayService',
            'App\\Infrastructure\\Messaging\\MessengerMessageBus',
        ];
        $violations = [];

        foreach (self::sources() as $class => $source) {
            if (!in_array($class, $allowed, true) && str_contains($source, '->dispatch(')) {
                $violations[] = $class;
            }
        }

        self::assertSame(
            [],
            $violations,
            'Messages must be recorded in the outbox inside the transaction; only OutboxRelayService dispatches them.',
        );
    }

    public function testOnlyConsoleRelaysOutbox(): void
    {
        $allowed = 'App\\Presentation\\Console\\Outbox\\RelayOutboxConsole';
        $violations = [];

        foreach (self::sources() as $class => $source) {
            if ($class !== $allowed && str_contains($source, '->relay(')) {
                $violations[] = $class;
            }
        }

        self::assertSame(
            [],
            $violations,
            'Use cases only write intents to the outbox; delivery belongs to the relay worker job.',
        );
    }

    public function testOnlyTransactionManagerFlushes(): void
    {
        $allowed = 'App\\Infrastructure\\Persistence\\Doctrine\\DoctrineTransactionManager';
        $violations = [];

        foreach (self::sources() as $class => $source) {
            if ($class !== $allowed && str_contains($source, '->flush(')) {
                $violations[] = $class;
            }
        }

        self::assertSame(
            [],
            $violations,
            'Only TransactionManagerInterface::run may flush: repositories and link adapters persist/remove and never flush.',
        );
    }

    private static function mutatesRepository(string $source): bool
    {
        foreach (self::MUTATION_PATTERNS as $pattern) {
            if (str_contains($source, $pattern)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param callable(string): bool $from
     * @param callable(string): bool $to
     */
    private static function assertNoImports(callable $from, callable $to, string $message): void
    {
        $violations = [];

        foreach (self::classes() as $class => $imports) {
            if (!$from($class)) {
                continue;
            }

            foreach ($imports as $import) {
                if ($to($import)) {
                    $violations[] = sprintf('%s -> %s', $class, $import);
                }
            }
        }

        self::assertSame([], $violations, $message);
    }

    private static function isUseCase(string $class): bool
    {
        return self::isInServiceNamespace($class)
            && (str_contains($class, '\\Action\\') || str_contains($class, '\\Query\\'));
    }

    private static function isService(string $class): bool
    {
        return self::isInServiceNamespace($class) && !self::isUseCase($class);
    }

    private static function isInServiceNamespace(string $class): bool
    {
        return str_starts_with($class, self::SERVICE_NAMESPACE);
    }

    private static function isController(string $class): bool
    {
        return str_starts_with($class, 'App\\Presentation\\Controller\\');
    }

    private static function isJobEntry(string $class): bool
    {
        return str_starts_with($class, 'App\\Presentation\\Console\\')
            || str_starts_with($class, 'App\\Infrastructure\\Messaging\\');
    }

    private static function isCollaborator(string $class): bool
    {
        foreach (['Policy', 'Mapper', 'Cache'] as $namespace) {
            if (str_starts_with($class, 'App\\Application\\'.$namespace.'\\')) {
                return true;
            }
        }

        return false;
    }

    private static function isPresentation(string $class): bool
    {
        return str_starts_with($class, 'App\\Presentation\\');
    }

    private static function isInfrastructure(string $class): bool
    {
        return str_starts_with($class, 'App\\Infrastructure\\');
    }

    /**
     * @return array<string, list<string>>
     */
    private static function classes(): array
    {
        if (self::$imports !== null) {
            return self::$imports;
        }

        $classes = [];

        foreach (self::sources() as $class => $contents) {
            $classes[$class] = self::importsOf($contents);
        }

        self::$imports = $classes;

        return self::$imports;
    }

    /**
     * @return array<string, string>
     */
    private static function sources(): array
    {
        if (self::$sources !== null) {
            return self::$sources;
        }

        $sources = [];

        foreach (self::phpFiles(self::SOURCE_ROOT) as $path) {
            $contents = file_get_contents($path);

            if ($contents === false) {
                continue;
            }

            $sources[self::classNameOf($path)] = $contents;
        }

        self::$sources = $sources;

        return self::$sources;
    }

    /**
     * @return list<string>
     */
    private static function phpFiles(string $directory): array
    {
        $paths = [];

        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $directory.DIRECTORY_SEPARATOR.$entry;

            if (is_dir($path)) {
                $paths = [...$paths, ...self::phpFiles($path)];

                continue;
            }

            if (str_ends_with($entry, '.php')) {
                $paths[] = $path;
            }
        }

        return $paths;
    }

    private static function classNameOf(string $path): string
    {
        $normalized = str_replace('\\', '/', $path);
        $marker = '/src/';
        $position = strpos($normalized, $marker);

        if ($position === false) {
            throw new LogicException(sprintf('Path %s is outside %s.', $path, $marker));
        }

        $relative = substr($normalized, $position + strlen($marker));

        return 'App\\'.str_replace('/', '\\', substr($relative, 0, -strlen('.php')));
    }

    /**
     * @return list<string>
     */
    private static function importsOf(string $contents): array
    {
        $count = preg_match_all(
            '/^use\s+(?!function\s|const\s)([A-Za-z0-9_\\\\]+)(?:\s+as\s+[A-Za-z0-9_]+)?;/m',
            $contents,
            $matches,
        );

        if ($count === false || $count === 0) {
            return [];
        }

        return $matches[1];
    }
}
