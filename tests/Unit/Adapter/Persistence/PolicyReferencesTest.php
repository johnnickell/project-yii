<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Persistence;

use App\Adapter\Persistence\Account\AccountSql;
use App\Adapter\Persistence\Account\Repository\SqlAgentRepository;
use App\Adapter\Persistence\Account\Repository\SqlManagedPolicyUserRepository;
use DateTimeImmutable;
use Fight\AccessControl\Domain\AccessControl\Agent\Agent;
use Fight\AccessControl\Domain\AccessControl\Agent\AgentCredentialId;
use Fight\AccessControl\Domain\AccessControl\Agent\AgentId;
use Fight\AccessControl\Domain\AccessControl\Agent\AgentName;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSession;
use Fight\AccessControl\Domain\AccessControl\Role\RoleId;
use Fight\AccessControl\Domain\AccessControl\User\User;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Domain\Repository\Pagination;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use UnexpectedValueException;

/**
 * Class PolicyReferencesTest
 */
#[CoversClass(SqlAgentRepository::class)]
#[CoversClass(SqlManagedPolicyUserRepository::class)]
#[CoversClass(AccountSql::class)]
final class PolicyReferencesTest extends AccountDatabaseTestCase
{
    /**
     * Checks each appropriate reference table and exact identity without pagination
     */
    public function testFindsAgentAndUserAssignments(): void
    {
        [$db, $command] = $this->database(false);
        $command->method('queryScalar')->willReturnOnConsecutiveCalls(true, false);
        $sql = new AccountSql($db);

        self::assertTrue(new SqlAgentRepository($sql)->hasPermissionAssignment(self::permissionId()));
        self::assertFalse(new SqlManagedPolicyUserRepository($sql)->hasRoleAssignment(RoleId::fromString(self::ROLE)));
    }

    /**
     * Rejects an incomplete or missing storage result instead of inferring absence
     */
    public function testFailsClosedOnIncompleteReferenceRead(): void
    {
        [$db, $command] = $this->database(false);
        $command->method('queryScalar')->willReturn(null);

        $this->expectException(UnexpectedValueException::class);
        new SqlAgentRepository(new AccountSql($db))->hasPermissionAssignment(self::permissionId());
    }

    /**
     * Keeps the Agent interface closed except for the planner's exact reference read
     */
    #[DataProvider('agentOperations')]
    public function testRejectsAgentOperations(string $operation): void
    {
        [$db] = $this->database(false);
        $repository = new SqlAgentRepository(new AccountSql($db));
        $agent = $this->createStub(Agent::class);

        $this->expectExceptionMessage('Agent operations are not configured.');
        match ($operation) {
            'contract' => $repository->getOperationContract(),
            'identity' => $repository->getById(AgentId::generate()),
            'credential' => $repository->getByCredentialId(AgentCredentialId::generate()),
            'list' => $repository->getAll(Pagination::strict()),
            'rename' => $repository->rename(
                AgentId::generate(),
                AgentName::fromString('Fixture'),
                static fn (): DateTimeImmutable => self::time()
            ),
            'replace' => $repository->replace($agent, $agent),
            'validate' => $repository->validatePermissionAssignments([]),
            'assign' => $repository->replacePermissionAssignments($agent, $agent),
            'add' => $repository->add($agent),
            default => self::fail('Unknown fixture operation'),
        };
    }

    /**
     * Returns the deliberately disabled Agent interfaces
     *
     * @return iterable<string, array{string}>
     */
    public static function agentOperations(): iterable
    {
        $operations = ['contract', 'identity', 'credential', 'list', 'rename', 'replace', 'validate', 'assign', 'add'];
        foreach ($operations as $name) {
            yield $name => [$name];
        }
    }

    /**
     * Excludes User authority and mutations from the private reference adapter
     */
    #[DataProvider('userOperations')]
    public function testRejectsUserOperations(string $operation): void
    {
        [$db] = $this->database(false);
        $repository = new SqlManagedPolicyUserRepository(new AccountSql($db));
        $user = $this->createStub(User::class);

        $this->expectException(LogicException::class);
        match ($operation) {
            'email' => $repository->getByEmail(EmailAddress::fromString('fixture@example.test')),
            'id' => $repository->getById(UserId::generate()),
            'recovery' => $repository->validateRecoveryAuthority($user),
            'authentication' => $repository->replaceAuthenticationAuthority($user, $user),
            'refresh' => $repository->replaceAuthenticationAuthorityAndAddRefreshSession(
                $user,
                $user,
                $this->createStub(RefreshSession::class)
            ),
            'check assignment' => $repository->validateRoleAssignmentReference(RoleId::fromString(self::ROLE)),
            'assignments' => $repository->replaceRoleAssignments($user, $user),
            'email reservation' => $repository->replaceEmailChangeReservation($user, $user),
            'email confirm' => $repository->replaceEmailChangeConfirmation($user, $user),
            'email invite' => $repository->replacePendingInvitationEmail($user, $user),
            'registration' => $repository->replacePendingRegistration($user, $user),
            'lifecycle' => $repository->replaceLifecycleState($user, $user),
            'list' => $repository->getAll(Pagination::strict()),
            'add' => $repository->add($user),
            'add assignments' => $repository->addWithRoleAssignments($user, []),
            default => self::fail('Unknown fixture operation'),
        };
    }

    /**
     * Returns the deliberately disabled User interfaces
     *
     * @return iterable<string, array{string}>
     */
    public static function userOperations(): iterable
    {
        foreach (
            [
            'email', 'id', 'recovery', 'authentication', 'refresh', 'check assignment', 'assignments',
            'email reservation', 'email confirm', 'email invite', 'registration', 'lifecycle', 'list', 'add',
            'add assignments'
            ] as $name
        ) {
            yield $name => [$name];
        }
    }
}
