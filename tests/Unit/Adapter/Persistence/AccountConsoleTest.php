<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Persistence;

use App\Adapter\Console\AccountMigrateCommand;
use App\Adapter\Console\AccountPolicyCommand;
use App\Adapter\Console\BootstrapInvitationCommand;
use App\Adapter\Console\BootstrapSuperAdminCommand;
use App\Adapter\Console\DeliverInvitationsCommand;
use App\Adapter\Container\AccountConsoleProvider;
use App\Adapter\Container\SynchronousMessagingProvider;
use App\Adapter\Persistence\Account\AccountMigrations;
use App\Adapter\Persistence\Account\AccountSql;
use App\Adapter\Persistence\Account\Repository\SqlRoleRepository;
use Fight\AccessControl\Application\AccessControl\ActivationGrant\CommandHandler\DeliverUserInvitationHandler;
use Fight\AccessControl\Application\AccessControl\ActivationGrant\CommandHandler\ExpireInvitationDeliveryHandler;
use Fight\AccessControl\Application\AccessControl\ActivationGrant\CommandHandler\ResendInvitationDeliveryHandler;
use Fight\AccessControl\Application\AccessControl\ActivationGrant\CommandHandler\RetryInvitationDeliveryHandler;
use Fight\AccessControl\Application\AccessControl\ActivationGrant\QueryHandler\FindInvitationDeliveryStatusHandler;
use Fight\AccessControl\Application\AccessControl\Bootstrap\CommandHandler\BootstrapSuperAdminHandler;
use Fight\AccessControl\Application\AccessControl\ManagedPolicy\CommandHandler\ReconcileManagedPolicyHandler;
use Fight\AccessControl\Application\AccessControl\ManagedPolicy\QueryHandler\PreviewManagedPolicyHandler;
use Fight\AccessControl\Application\AccessControl\PasswordResetGrant\CommandHandler\DeliverPasswordResetHandler;
use Fight\AccessControl\Application\AccessControl\PasswordResetGrant\CommandHandler\ExpirePasswordResetDeliveryHandler;
use Fight\AccessControl\Application\AccessControl\User\QueryHandler\GetUserByIdHandler;
use Fight\AccessControl\Domain\AccessControl\ManagedPolicy\Command\ReconcileManagedPolicy;
use Fight\AccessControl\Domain\AccessControl\ManagedPolicy\ManagedPolicyPlan;
use Fight\AccessControl\Domain\AccessControl\ManagedPolicy\Query\PreviewManagedPolicy;
use Fight\Common\Adapter\Messaging\Command\Sync\Routing\CommandRouter;
use Fight\Common\Adapter\Messaging\Query\Routing\QueryRouter;
use Fight\Common\Adapter\Messaging\Query\RoutingQueryBus;
use Fight\Common\Application\Error\Exception\RuleViolation;
use Fight\Common\Application\Messaging\Command\CommandBus;
use Fight\Common\Application\Messaging\Command\SynchronousCommandBus;
use Fight\Common\Application\Messaging\Query\QueryBus;
use LogicException;
use PDO;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Tester\CommandTester;
use Yiisoft\Db\Driver\Pdo\PdoConnectionInterface;
use Yiisoft\Db\Pgsql\Connection;
use Yiisoft\Di\BuildingException;
use Yiisoft\Di\Container;
use Yiisoft\Di\ContainerConfig;

/**
 * Class AccountConsoleTest
 */
#[CoversClass(AccountConsoleProvider::class)]
#[CoversClass(SynchronousMessagingProvider::class)]
#[CoversClass(AccountPolicyCommand::class)]
#[CoversClass(AccountMigrateCommand::class)]
#[CoversClass(AccountSql::class)]
#[CoversClass(AccountMigrations::class)]
#[CoversClass(SqlRoleRepository::class)]
final class AccountConsoleTest extends AccountDatabaseTestCase
{
    private const string EMPTY_POLICY = '{"permissions":[],"roles":[],"referenced_permission_ids":[]}';
    private const string BOOTSTRAP_POLICY = <<<'JSON'
        {
            "permissions": [],
            "roles": [
                {"id": "83df57ea-2dac-43b2-b79f-0986ca59a198", "name": "ROLE_USER", "permission_ids": []},
                {"id": "92c09e4b-59a7-40e2-aa6c-89837ab30d76", "name": "ROLE_SUPER_ADMIN", "permission_ids": []}
            ],
            "referenced_permission_ids": []
        }
        JSON;

    /**
     * Refuses writes before looking up the schema or dispatching the command
     */
    public function testApplyNeedsConfirmation(): void
    {
        $db = $this->createMock(PdoConnectionInterface::class);
        $db->expects(self::never())->method('createCommand');
        $command = new AccountPolicyCommand(
            new AccountSql($db),
            static fn (): string => self::EMPTY_POLICY,
            $this->createStub(QueryBus::class),
            $this->createStub(SynchronousCommandBus::class)
        );

        self::assertSame(2, new CommandTester($command)->execute(['operation' => 'apply']));
    }

    /**
     * Reports the prerequisite without running operations on an old or missing schema
     */
    #[DataProvider('oldSchema')]
    public function testChecksSchemaBeforePolicy(bool $exists, int $version): void
    {
        [$db, $sql] = $this->database();
        $sql->method('queryScalar')->willReturnOnConsecutiveCalls($exists, $version);
        $command = new AccountPolicyCommand(
            new AccountSql($db),
            static fn (): string => self::EMPTY_POLICY,
            $this->createStub(QueryBus::class),
            $this->createStub(SynchronousCommandBus::class)
        );
        $tester = new CommandTester($command);

        self::assertSame(1, $tester->execute(['operation' => 'preview']));
        self::assertStringContainsString('Run account:migrate', $tester->getDisplay());
    }

    /**
     * Returns both prerequisite failures
     *
     * @return iterable<string, array{bool, int}>
     */
    public static function oldSchema(): iterable
    {
        yield 'absent schema' => [false, 0];
        yield 'version one' => [true, 1];
    }

    /**
     * Dispatches preview and apply only through their owned package operation buses
     */
    #[DataProvider('policyCalls')]
    public function testDispatchesOrRefuses(string $operation, string|false $policy, string $outcome, int $status): void
    {
        [$db, $sql] = $this->database();
        $sql->method('queryScalar')->willReturnOnConsecutiveCalls(true, AccountMigrations::LATEST);
        $queries = $this->createMock(QueryBus::class);
        $queries->expects($operation === 'preview' && $policy !== false ? self::once() : self::never())
            ->method('fetch')->with(self::isInstanceOf(PreviewManagedPolicy::class))
            ->willReturn($outcome === 'wrong view' ? null : new ManagedPolicyPlan([], []));
        $commands = $this->createMock(SynchronousCommandBus::class);
        $applies = $operation === 'apply';
        $expectation = $commands->expects($applies ? self::once() : self::never())
            ->method('execute')->with(self::isInstanceOf(ReconcileManagedPolicy::class));
        if ($outcome === 'conflict') {
            $expectation->willThrowException(new RuleViolation('Internal fixture detail'));
        }

        $command = new AccountPolicyCommand(
            new AccountSql($db),
            static fn (): string|false => $policy,
            $queries,
            $commands
        );
        $tester = new CommandTester($command);

        self::assertSame($status, $tester->execute(['operation' => $operation, '--confirm' => $applies]));
        self::assertStringNotContainsString('Internal fixture detail', $tester->getDisplay());
    }

    /**
     * Returns meaningful console operation outcomes
     *
     * @return iterable<string, array{string, string|false, string, int}>
     */
    public static function policyCalls(): iterable
    {
        yield 'read-only plan' => ['preview', self::EMPTY_POLICY, 'preview', 0];
        yield 'confirmed apply' => ['apply', self::EMPTY_POLICY, 'apply', 0];
        yield 'denied by policy' => ['apply', self::EMPTY_POLICY, 'conflict', 1];
        yield 'missing versioned source' => ['preview', false, 'missing', 1];
        yield 'wrong view' => ['preview', self::EMPTY_POLICY, 'wrong view', 1];
    }

    /**
     * Registers the released planner and the migration against the configured console database
     */
    public function testBindsSetupWithoutOpeningOtherConnections(): void
    {
        $provider = new AccountConsoleProvider(static fn (string $path): string => match ($path) {
            'var/postgresql.password' => str_repeat('a', 64),
            'config/account-policy.json' => self::BOOTSTRAP_POLICY,
            default => 'fixture migration',
        }, 'https://yii.example.test');
        $container = new Container(ContainerConfig::create()->withProviders([$provider]));
        self::assertInstanceOf(Connection::class, $container->get(PdoConnectionInterface::class));
        [$db, $sql] = $this->database();
        $sql->method('queryScalar')->willReturnOnConsecutiveCalls(
            null,
            AccountMigrations::LATEST - 1,
            true,
            AccountMigrations::LATEST
        );
        $sql->method('queryAll')->willReturn([]);
        $pdo = $this->createMock(PDO::class);
        $pdo->expects(self::once())->method('exec')->with('fixture migration')->willReturn(0);
        $db->method('getPdo')->willReturn($pdo);
        $container = new Container(ContainerConfig::create()->withDefinitions([
            ...$provider->getDefinitions(),
            PdoConnectionInterface::class => $db
        ]));
        self::assertSame($container->get(CommandBus::class), $container->get(SynchronousCommandBus::class));
        $queryBus = $container->get(QueryBus::class);
        self::assertInstanceOf(RoutingQueryBus::class, $queryBus);
        self::assertSame($queryBus, $container->get(QueryBus::class));
        $queryRouter = $container->get(QueryRouter::class);
        $queries = [
            PreviewManagedPolicyHandler::class, GetUserByIdHandler::class, FindInvitationDeliveryStatusHandler::class
        ];
        foreach ($queries as $handler) {
            self::assertSame($container->get($handler), $queryRouter->getHandler($handler::queryRegistration()));
        }
        $router = $container->get(CommandRouter::class);
        foreach (
            [
            ReconcileManagedPolicyHandler::class,
            BootstrapSuperAdminHandler::class,
            RetryInvitationDeliveryHandler::class,
            ResendInvitationDeliveryHandler::class,
            ExpireInvitationDeliveryHandler::class,
            DeliverUserInvitationHandler::class,
            ExpirePasswordResetDeliveryHandler::class,
            DeliverPasswordResetHandler::class
            ] as $handler
        ) {
            self::assertInstanceOf($handler, $router->getHandler($handler::commandRegistration()));
        }

        self::assertInstanceOf(DeliverInvitationsCommand::class, $container->get(DeliverInvitationsCommand::class));
        self::assertInstanceOf(BootstrapSuperAdminCommand::class, $container->get(BootstrapSuperAdminCommand::class));
        self::assertInstanceOf(BootstrapInvitationCommand::class, $container->get(BootstrapInvitationCommand::class));
        $migration = new CommandTester($container->get(AccountMigrateCommand::class));
        $policy = new CommandTester($container->get(AccountPolicyCommand::class));
        self::assertSame(0, $migration->execute([]));
        self::assertSame(0, $policy->execute(['operation' => 'preview']));
    }

    /**
     * A missing policy or missing Super Admin definition cannot construct a bootstrap writer
     */
    #[DataProvider('bootstrapPolicyPrerequisites')]
    public function testBootstrapRequiresVersionedPolicy(string|false $policy): void
    {
        $provider = new AccountConsoleProvider(static fn (): string|false => $policy);
        [$db] = $this->database();
        $container = new Container(ContainerConfig::create()->withDefinitions([
            ...$provider->getDefinitions(),
            PdoConnectionInterface::class => $db
        ]));

        $this->expectException(BuildingException::class);
        $container->get(BootstrapSuperAdminHandler::class);
    }

    /** @return iterable<string, array{string|false}> */
    public static function bootstrapPolicyPrerequisites(): iterable
    {
        yield 'no policy' => [false];
        yield 'no designated Role' => [self::EMPTY_POLICY];
    }

    /**
     * Refuses to initialize the delivery worker before it can scan queued work
     */
    #[DataProvider('invalidDeliveryOrigins')]
    public function testDeliveryWorkerRequiresHttpsOrigin(string|false $origin): void
    {
        $provider = new AccountConsoleProvider(static fn (): false => false, $origin);
        $db = $this->createMock(PdoConnectionInterface::class);
        $db->expects(self::never())->method('createCommand');
        $container = new Container(ContainerConfig::create()->withDefinitions([
            ...$provider->getDefinitions(),
            PdoConnectionInterface::class => $db
        ]));

        $this->expectException(BuildingException::class);
        $this->expectExceptionMessage('Set YII_ACCOUNT_ORIGIN to the verified HTTPS origin');
        $container->get(DeliverInvitationsCommand::class);
    }

    /** @return iterable<string, array{string|false}> */
    public static function invalidDeliveryOrigins(): iterable
    {
        yield 'unset' => [false];
        yield 'not HTTPS' => ['http://yii.example.test'];
    }

    /**
     * Denies missing or unusable credentials before trying any database connection
     */
    public function testMissingSecretIsActionable(): void
    {
        $provider = new AccountConsoleProvider(static fn (): false => false);
        $definition = $provider->getDefinitions()[PdoConnectionInterface::class];
        self::assertIsCallable($definition);

        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Prepare var/postgresql.password');
        $definition();
    }

    /**
     * Refuses malformed, unsupported, downgrade and unreadable migration requests
     */
    #[DataProvider('migrationFailures')]
    public function testRefusesUnusableMigration(string $target, int $current, string $hint, int $exit): void
    {
        [$db, $sql] = $this->database();
        $sql->method('queryScalar')->willReturnOnConsecutiveCalls(null, $current);
        $migrations = new AccountMigrations($db, static fn (): false => false);
        $tester = new CommandTester(new AccountMigrateCommand($migrations));

        self::assertSame($exit, $tester->execute(['--to' => $target]));
        self::assertStringContainsString($hint, $tester->getDisplay());
    }

    /**
     * Returns safe setup failure outcomes
     *
     * @return iterable<string, array{string, int, string, int}>
     */
    public static function migrationFailures(): iterable
    {
        yield 'not numeric' => ['x', 0, 'numeric', 2];
        yield 'unsupported' => [(string) (AccountMigrations::LATEST + 1), 0, 'Unsupported', 1];
        yield 'downgrade' => ['1', 2, 'downgrades', 1];
        yield 'unreadable migration' => ['2', 1, 'Check the PostgreSQL service', 1];
    }
}
