<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Persistence;

use App\Adapter\Console\DeliverInvitationsCommand;
use App\Adapter\Console\FirstAdministratorCommand;
use App\Adapter\Container\AccountConsoleProvider;
use App\Adapter\Persistence\Account\AccountMigrations;
use App\Adapter\Persistence\Account\AccountSql;
use App\Adapter\Persistence\Account\LocalInvitationCredentials;
use App\Adapter\Persistence\Account\PendingAccountUser;
use App\Adapter\Persistence\Account\PolicyTransaction;
use App\Adapter\Persistence\Account\Repository\SqlActivationGrantRepository;
use App\Adapter\Persistence\Account\Repository\SqlFirstAdministratorReservationStore;
use App\Adapter\Persistence\Account\Repository\SqlUserRepository;
use App\Adapter\Persistence\Account\StoredInvitationDelivery;
use App\Adapter\Persistence\Account\StoredInvitationGrant;
use App\Application\AccessControl\Bootstrap\FirstAdministratorBootstrap;
use App\Domain\AccessControl\Bootstrap\FirstAdministratorPhase;
use App\Domain\AccessControl\Bootstrap\FirstAdministratorRecovery;
use App\Domain\AccessControl\Bootstrap\ReservedAdministrator;
use Fight\AccessControl\Domain\AccessControl\ManagedPolicy\ManagedPolicyChangeAction;
use Fight\AccessControl\Domain\AccessControl\ManagedPolicy\ManagedPolicyPlan;
use Fight\AccessControl\Domain\AccessControl\ManagedPolicy\ManagedRoleDefinition;
use Fight\AccessControl\Domain\AccessControl\ManagedPolicy\ManagedRolePlanItem;
use Fight\AccessControl\Domain\AccessControl\Role\Role;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\Role\RoleName;
use Fight\AccessControl\Domain\AccessControl\User\Command\InvitePendingUser;
use Fight\Common\Adapter\Persistence\Yii\YiiTransactionalUnitOfWork;
use Fight\Common\Application\Messaging\Command\SynchronousCommandBus;
use Fight\Common\Application\Messaging\Query\QueryBus;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Tester\CommandTester;
use Throwable;
use Yiisoft\Db\Driver\Pdo\PdoCommandInterface;
use Yiisoft\Db\Driver\Pdo\PdoConnectionInterface;
use Yiisoft\Db\Transaction\TransactionInterface;
use Yiisoft\Di\Container;
use Yiisoft\Di\ContainerConfig;

/**
 * Class FirstAdministratorFlowTest
 */
#[CoversClass(AccountConsoleProvider::class)]
#[CoversClass(AccountSql::class)]
#[CoversClass(SqlActivationGrantRepository::class)]
#[CoversClass(DeliverInvitationsCommand::class)]
#[CoversClass(FirstAdministratorBootstrap::class)]
#[CoversClass(FirstAdministratorCommand::class)]
#[CoversClass(SqlFirstAdministratorReservationStore::class)]
#[CoversClass(FirstAdministratorRecovery::class)]
#[CoversClass(ReservedAdministrator::class)]
#[CoversClass(LocalInvitationCredentials::class)]
#[CoversClass(PendingAccountUser::class)]
#[CoversClass(SqlUserRepository::class)]
#[CoversClass(StoredInvitationDelivery::class)]
#[CoversClass(StoredInvitationGrant::class)]
final class FirstAdministratorFlowTest extends AccountDatabaseTestCase
{
    private const string EMAIL = 'admin@example.test';

    /** @var array<string, list<array<string, mixed>>> */
    private array $tables = [];
    private bool $busy = false;
    private bool $inTransaction = false;
    private string $interruptWrite = '';
    private string $fixtureFault = '';

    /**
     * Resumes at each acknowledged boundary without losing the original identity or repeating audit
     */
    #[DataProvider('interruptions')]
    public function testOnlyOriginalReservationCanResume(string $write, string $phase): void
    {
        $this->interruptWrite = $write;
        $console = $this->console();

        self::assertSame(1, $this->runBootstrap($console, self::EMAIL, $write));
        self::assertArrayHasKey('account_first_administrator', $this->tables, $this->fixtureFault);
        $reservation = $this->tables['account_first_administrator'][0];
        $sql = new AccountSql($this->connection());
        $store = new SqlFirstAdministratorReservationStore(
            $sql,
            new SqlUserRepository($sql),
            new SqlActivationGrantRepository($sql)
        );
        $current = $store->current();
        self::assertInstanceOf(ReservedAdministrator::class, $current);
        self::assertSame($reservation['user_id'], $current->getUserId()->toString());
        self::assertSame(FirstAdministratorPhase::from($phase), $current->getPhase());
        self::assertCount((int) ($write !== 'account_user'), $this->tables['account_activation_grant'] ?? []);
        self::assertCount((int) ($write === 'complete'), $this->tables['account_user_role'] ?? []);
        $beforeRefusal = $this->tables;
        self::assertSame(1, $this->runBootstrap($console, 'different@example.test'));
        self::assertSame($beforeRefusal, $this->tables);
        $this->interruptWrite = '';
        self::assertSame(0, $this->runBootstrap($console, self::EMAIL));
        self::assertSame(0, $this->runBootstrap($console, self::EMAIL));

        $completed = $this->tables['account_first_administrator'][0];
        self::assertSame($reservation['user_id'], $completed['user_id']);
        self::assertSame('complete', $completed['phase']);
        self::assertCount(1, $this->tables['account_activation_grant']);
        self::assertCount(1, $this->tables['account_user_role']);
        self::assertCount(2, $this->tables['account_audit']);
    }

    /**
     * Returns each point after an acknowledged commit and before the next write
     *
     * @return iterable<string, array{string, string}>
     */
    public static function interruptions(): iterable
    {
        yield 'reservation' => ['account_user', 'reserved'];
        yield 'invitation committed, not acknowledged' => ['invited', 'reserved'];
        yield 'assignment committed, not acknowledged' => ['complete', 'invited'];
    }

    /**
     * Does not reserve an identity if another bootstrap holds the lock or the reserved policy is missing
     */
    #[DataProvider('prerequisites')]
    public function testRefusesBeforeReservation(bool $busy, bool $policy): void
    {
        $this->busy = $busy;
        $console = $this->console($policy);

        self::assertSame(1, $this->runBootstrap($console, self::EMAIL));
        self::assertArrayNotHasKey('account_first_administrator', $this->tables);
    }

    /**
     * Returns denied preconditions
     *
     * @return iterable<string, array{bool, bool}>
     */
    public static function prerequisites(): iterable
    {
        yield 'session lock' => [true, true];
        yield 'unapplied policy' => [false, false];
    }

    /**
     * Does not reissue or repair uncertain work when durable evidence contradicts the reservation
     */
    #[DataProvider('evidenceDisagreements')]
    public function testContradictoryEvidenceFailsClosed(string $defect): void
    {
        $console = $this->console();
        self::assertSame(0, $this->runBootstrap($console, self::EMAIL));
        match ($defect) {
            'reserved' => $this->tables['account_first_administrator'][0] = array_replace(
                $this->tables['account_first_administrator'][0],
                [
                    'phase'               => 'reserved',
                    'delivery_id'         => null,
                    'invitation_audit_id' => null,
                    'assignment_audit_id' => null
                ]
            ),
            'no reservation' => $this->tables['account_first_administrator'] = [],
            'mailbox' => $this->tables['account_activation_grant'][0]['email'] = 'different@example.test',
            'no Role' => $this->tables['account_user_role'] = [],
            'no audit' => $this->tables['account_audit'] = [],
            'duplicate audit' => $this->tables['account_audit'][] = $this->tables['account_audit'][0],
            'recorded audit ID' => $this->tables['account_first_administrator'][0]['invitation_audit_id'] = self::ROLE,
            'audit row ID' => $this->tables['account_audit'][0]['id'] = self::ROLE,
            'grant fact' => $this->changeAudit(0, 'grant_after'),
            'role fact' => $this->changeAudit(1, 'role_id'),
            default => $this->changeAudit(0, 'actor')
        };
        $before = $this->tables;

        self::assertSame(1, $this->runBootstrap($console, self::EMAIL));
        self::assertSame($before, $this->tables);
    }

    /**
     * Refuses an unacknowledged invitation with missing owning audit rather than dispatching again
     */
    public function testMissingAuditBeforeAcknowledgementCannotResume(): void
    {
        $this->interruptWrite = 'invited';
        $console = $this->console();
        self::assertSame(1, $this->runBootstrap($console, self::EMAIL));
        self::assertCount(1, $this->tables['account_activation_grant']);
        $this->interruptWrite = '';
        $this->tables['account_audit'] = [];
        $before = $this->tables;

        self::assertSame(1, $this->runBootstrap($console, self::EMAIL));
        self::assertSame($before, $this->tables);
    }

    /**
     * An advanced delivery can only belong to a completed bootstrap
     */
    #[DataProvider('deliveryAdvancePhases')]
    public function testAdvancedDeliveryRequiresCompletion(string $write, int $expected): void
    {
        $this->interruptWrite = $write;
        $console = $this->console();
        self::assertSame((int) ($write !== ''), $this->runBootstrap($console, self::EMAIL));
        $this->interruptWrite = '';
        $row = &$this->tables['account_activation_grant'][0];
        $row['status'] = 'expired';
        $row['revision'] = 1;
        $row['ciphertext'] = null;
        $row['due_at'] = $row['expires_at'];
        $before = $this->tables;

        self::assertSame($expected, $this->runBootstrap($console, self::EMAIL));
        self::assertSame($before, $this->tables);
    }

    /** @return iterable<string, array{string, int}> */
    public static function deliveryAdvancePhases(): iterable
    {
        yield 'before invitation acknowledgement' => ['invited', 1];
        yield 'before assignment' => ['account_user_role', 1];
        yield 'before completion' => ['complete', 1];
        yield 'after completion' => ['', 0];
    }

    /**
     * Returns contradictory and missing evidence scenarios
     *
     * @return iterable<string, array{string}>
     */
    public static function evidenceDisagreements(): iterable
    {
        yield 'prior administrator without reservation' => ['no reservation'];
        yield 'reserved phase with committed Role assignment and audit' => ['reserved'];
        yield 'invitation email altered' => ['mailbox'];
        yield 'role membership lost' => ['no Role'];
        yield 'required audit absent' => ['no audit'];
        yield 'ambiguous audit' => ['duplicate audit'];
        yield 'wrong recorded audit ID' => ['recorded audit ID'];
        yield 'audit row and payload identify different evidence' => ['audit row ID'];
        yield 'audit does not describe grant' => ['grant fact'];
        yield 'audit does not describe role' => ['role fact'];
        yield 'audit is about another actor' => ['audit actor'];
    }

    /**
     * Refuses missing policy input or an unexpected view without reserving any identity
     */
    #[DataProvider('unusablePolicy')]
    public function testPolicyEvidenceMustBeUsable(string|false $policy, ?ManagedPolicyPlan $view): void
    {
        $query = $this->createStub(QueryBus::class);
        $query->method('fetch')->willReturn($view);
        $this->expectException(LogicException::class);

        $this->service($query, $policy)->reservedRole();
    }

    /**
     * Returns unusable policy sources and query results
     *
     * @return iterable<string, array{string|false, ?ManagedPolicyPlan}>
     */
    public static function unusablePolicy(): iterable
    {
        yield 'missing source' => [false, null];
        yield 'unexpected view' => ['{"permissions":[],"roles":[],"referenced_permission_ids":[]}', null];
        yield 'reserved Role missing' => [
            '{"permissions":[],"roles":[],"referenced_permission_ids":[]}',
            new ManagedPolicyPlan([], [])
        ];
    }

    /**
     * Never sends a second issuance command after a handler returns without verified progress
     */
    public function testStopsWhenBusDoesNotAdvanceReservation(): void
    {
        $query = $this->createStub(QueryBus::class);
        $query->method('fetch')->willReturn(new ManagedPolicyPlan([], [new ManagedRolePlanItem(
            new ManagedRoleDefinition(RoleId::fromString(self::ROLE), RoleName::fromString(Role::SUPER_ADMIN_NAME), []),
            ManagedPolicyChangeAction::UNCHANGED
        )]));
        $bus = $this->createMock(SynchronousCommandBus::class);
        $bus->expects(self::once())->method('execute')->with(self::isInstanceOf(InvitePendingUser::class));
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('did not advance');

        $this->service($query, '{"permissions":[],"roles":[],"referenced_permission_ids":[]}')->run(
            EmailAddress::fromString(self::EMAIL),
            $bus
        );
    }

    /**
     * Treats an empty worker scan as no work, not a provider success
     */
    public function testEmptyWorkerScanDoesNotSend(): void
    {
        $command = new CommandTester($this->console()->get(DeliverInvitationsCommand::class));

        self::assertSame(0, $command->execute([]));
        self::assertStringContainsString('0 eligible, 0 recorded as delivered', $command->getDisplay());
        self::assertStringContainsString('Password reset work: 0 due, 0 expired', $command->getDisplay());
    }

    /**
     * Configures the real handlers against an in-memory SQL command double
     */
    private function console(bool $policy = true): Container
    {
        if ($policy) {
            $this->tables['account_permission'] = [array_replace(self::permissionRow(), ['managed' => true])];
            $this->tables['account_role'] = [array_replace(self::roleRow(), ['name' => Role::SUPER_ADMIN_NAME])];
        }

        $policySource = json_encode([
            'permissions'               => [['id' => self::PERMISSION, 'name' => 'CUSTOM', 'tier' => 'ADMIN_SAFE']],
            'roles'                     => [[
                'id'             => self::ROLE,
                'name'           => Role::SUPER_ADMIN_NAME,
                'permission_ids' => [self::PERMISSION]
            ]],
            'referenced_permission_ids' => []
        ], JSON_THROW_ON_ERROR);
        $provider = new AccountConsoleProvider(static fn (string $path): string => match ($path) {
            'config/account-policy.json' => $policySource,
            'var/invitation.key'          => str_repeat('a', 64),
            default                       => throw new LogicException('Unexpected fixture file read.')
        }, 'https://yii.example.test');

        $definitions = $provider->getDefinitions();
        $definitions[PdoConnectionInterface::class] = $this->connection();

        return new Container(ContainerConfig::create()->withDefinitions($definitions));
    }

    /**
     * Simulates a database audit read with a valid but wrong relationship
     */
    private function changeAudit(int $index, string $field): void
    {
        $evidence = (string) $this->tables['account_audit'][$index]['evidence'];
        $payload = json_decode($evidence, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($payload);
        $other = 'a8fac269-fcf0-4f29-957d-46bd1cac2deb';
        match ($field) {
            'grant_after' => $payload['facts']['grant_after']['id'] = $other,
            'role_id' => $payload['facts']['role_id'] = $other,
            default => $payload['actor'] = ['kind' => 'user', 'id' => $other]
        };
        $this->tables['account_audit'][$index]['evidence'] = json_encode($payload, JSON_THROW_ON_ERROR);
    }

    /**
     * Configures bootstrap with a controllable package preview or command acknowledgment
     */
    private function service(QueryBus $query, string|false $source): FirstAdministratorBootstrap
    {
        $db = $this->connection();
        $sql = new AccountSql($db);

        return new FirstAdministratorBootstrap(
            new PolicyTransaction(new YiiTransactionalUnitOfWork($db), $sql),
            new SqlFirstAdministratorReservationStore(
                $sql,
                new SqlUserRepository($sql),
                new SqlActivationGrantRepository($sql)
            ),
            $query,
            static fn (): string|false => $source
        );
    }

    /**
     * Runs the admitted command and verifies fixture diagnostics never reach the operator
     */
    private function runBootstrap(Container $console, string $email, string $interruption = ''): int
    {
        $command = new CommandTester($console->get(FirstAdministratorCommand::class));
        $result = $command->execute(['email' => $email, '--confirm-email' => $email]);
        if ($interruption !== '') {
            self::assertStringNotContainsString('fixture interruption', $command->getDisplay());
        }

        return $result;
    }

    /**
     * Keeps transaction rollback and query results explicit in this database-free Unit fixture
     */
    private function connection(): PdoConnectionInterface
    {
        $db = $this->createStub(PdoConnectionInterface::class);
        $db->method('isActive')->willReturn(true);
        $transaction = $this->createStub(TransactionInterface::class);
        $db->method('getTransaction')->willReturnCallback(
            fn (): ?TransactionInterface => $this->inTransaction ? $transaction : null
        );
        $db->method('transaction')->willReturnCallback(function (callable $action): mixed {
            $before = $this->tables;
            $this->inTransaction = true;
            try {
                return $action();
            } catch (Throwable $error) {
                $this->tables = $before;
                $this->fixtureFault = $error::class.': '.$error->getMessage();
                throw $error;
            } finally {
                $this->inTransaction = false;
            }
        });
        $db->method('createCommand')->willReturnCallback($this->statement(...));

        return $db;
    }

    /**
     * Returns the result for the explicitly simulated SQL boundary
     *
     * @phpstan-param array<string, mixed> $bind
     */
    private function statement(?string $sql = null, array $bind = []): PdoCommandInterface
    {
        $sql ??= '';
        $query = $this->createStub(PdoCommandInterface::class);
        $version = $sql === 'SELECT version FROM account_schema_version';
        $query->method('queryScalar')->willReturnCallback(fn () => match (true) {
            str_contains($sql, 'pg_try_advisory_lock') => !$this->busy,
            $version => AccountMigrations::LATEST,
            str_contains($sql, 'EXISTS') => $this->reference($sql, $bind),
            default => true
        });
        $query->method('queryAll')->willReturnCallback(fn (): array => $this->rows($sql, $bind));
        $query->method('execute')->willReturn(1);
        $query->method('insert')->willReturnCallback(function (string $table, array $values) use ($query) {
            $this->checkInterruption($table);
            $this->tables[$table][] = $values;

            return $query;
        });
        $query->method('update')->willReturnCallback(function (string $table, array $values) use ($query) {
            $this->checkInterruption((string) ($values['phase'] ?? ''));
            $this->tables[$table][0] = array_replace($this->tables[$table][0], $values);

            return $query;
        });

        return $query;
    }

    /**
     * Finds matching Role references in the fixture
     *
     * @phpstan-param array<string, mixed> $bind
     */
    private function reference(string $sql, array $bind): bool
    {
        return match (true) {
            str_contains($sql, 'FROM account_role WHERE id') => $this->tables['account_role'] !== [],
            str_contains($sql, 'FROM account_user_role WHERE role_id') => $this->rows($sql, $bind) !== [],
            default => false
        };
    }

    /**
     * Maps named results to the query shape used at the owned boundary
     *
     * @phpstan-param array<string, mixed> $bind
     * @return list<array<string, mixed>>
     */
    private function rows(string $sql, array $bind): array
    {
        if (str_contains($sql, 'FROM account_first_administrator WHERE singleton')) {
            return $this->tables['account_first_administrator'] ?? [];
        }

        if (str_starts_with($sql, 'SELECT r.*')) {
            return $this->tables['account_role'] ?? [];
        }

        if (str_contains($sql, 'FROM account_permission')) {
            return $this->tables['account_permission'] ?? [];
        }

        if (str_contains($sql, 'FROM account_user_role')) {
            $hasUser = str_contains($sql, 'WHERE user_id');
            $filter = $hasUser ? 'user_id' : 'role_id';
            $select = $hasUser ? 'role_id' : 'user_id';

            return array_values(array_map(
                static fn (array $row): array => [$select => $row[$select]],
                array_filter(
                    $this->tables['account_user_role'] ?? [],
                    static fn (array $row) => $row[$filter] === $bind['id']
                )
            ));
        }

        if (preg_match('/^SELECT (?:\*|evidence) FROM (account_\w+) WHERE (\w+) = :\w+$/D', $sql, $fields) === 1) {
            [, $table, $key] = $fields;

            return array_values(array_filter(
                $this->tables[$table] ?? [],
                static fn (array $row) => $row[$key] === reset($bind)
            ));
        }

        if (str_contains($sql, 'SELECT id, evidence FROM account_audit')) {
            return array_values(array_filter($this->tables['account_audit'] ?? [], static function (array $row) use (
                $bind
            ): bool {
                $payload = json_decode((string) $row['evidence'], true, flags: JSON_THROW_ON_ERROR);

                return $payload['action'] === $bind['action']
                    && ($payload['actor']['id'] === $bind['actor'] || $payload['subject']['id'] === $bind['subject']);
            }));
        }

        if (
            str_contains($sql, 'JOIN account_first_administrator')
            || str_contains($sql, 'FROM account_password_reset g')
        ) {
            return [];
        }

        throw new LogicException('Unexpected fixture query.');
    }

    /**
     * Simulates a lost process before its next durable write
     */
    private function checkInterruption(string $write): void
    {
        if ($write !== '' && $this->interruptWrite === $write) {
            throw new LogicException('fixture interruption');
        }
    }
}
