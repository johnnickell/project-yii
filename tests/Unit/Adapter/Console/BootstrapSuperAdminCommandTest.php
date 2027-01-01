<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Console;

use App\Adapter\Console\BootstrapInvitationCommand;
use App\Adapter\Console\BootstrapSuperAdminCommand;
use DateTimeImmutable;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationDeliveryId;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationOrigin;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Command\ResendInvitationDelivery;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Command\RetryInvitationDelivery;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Query\FindInvitationDeliveryStatus;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Query\InvitationDeliveryStatusView;
use Fight\AccessControl\Domain\AccessControl\Audit\SystemId;
use Fight\AccessControl\Domain\AccessControl\Bootstrap\Command\BootstrapSuperAdmin;
use Fight\AccessControl\Domain\AccessControl\Bootstrap\Exception\BootstrapCommitUncertainException;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDeliveryStatus;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\Query\CredentialDeliveryAbsent;
use Fight\AccessControl\Domain\AccessControl\User\Query\GetUserById;
use Fight\AccessControl\Domain\AccessControl\User\Query\UserView;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\AccessControl\Domain\AccessControl\User\UserState;
use Fight\Common\Application\Error\Exception\ResourceNotFound;
use Fight\Common\Application\Error\Exception\StateConflict;
use Fight\Common\Application\Messaging\Command\SynchronousCommandBus;
use Fight\Common\Application\Messaging\Query\QueryBus;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Class BootstrapSuperAdminCommandTest
 */
#[CoversClass(BootstrapSuperAdminCommand::class)]
#[CoversClass(BootstrapInvitationCommand::class)]
final class BootstrapSuperAdminCommandTest extends TestCase
{
    private const string EMAIL = 'example-admin@example.test';
    private const string SYSTEM = '00000000-0000-0000-0000-000000000000';

    /**
     * Refuses invalid or unconfirmed input before dispatch without revealing the mailbox
     *
     * @phpstan-param array<string, bool|string> $options
     */
    #[DataProvider('refusals')]
    public function testAdmissionRefuses(string $email, array $options, string $message): void
    {
        $bus = $this->createMock(SynchronousCommandBus::class);
        $bus->expects(self::never())->method('execute');
        $tester = new CommandTester(new BootstrapSuperAdminCommand($bus, SystemId::generate()));

        self::assertSame(2, $tester->execute(['email' => $email, ...$options]));
        self::assertStringContainsString($message, $tester->getDisplay());
        self::assertStringNotContainsString($email, $tester->getDisplay());
        self::assertStringNotContainsString('User ID', $tester->getDisplay());
    }

    /** @return iterable<string, array{string, array<string, bool|string>, string}> */
    public static function refusals(): iterable
    {
        yield 'missing confirmation' => [self::EMAIL, [], '--confirm'];
        yield 'invalid address' => ['not-an-address', ['--confirm' => true], 'Invalid administrator email address.'];
        yield 'retired option' => [self::EMAIL, ['--confirm-email' => self::EMAIL], 'Invalid bootstrap arguments.'];
    }

    /**
     * Retains the actual dispatched User ID and distinguishes refusal, uncertain outcome and success
     */
    #[DataProvider('outcomes')]
    public function testReportsOriginalAttempt(string $outcome, int $status, string $message): void
    {
        $bus = $this->createMock(SynchronousCommandBus::class);
        $attempt = null;
        $bus->expects(self::once())->method('execute')->willReturnCallback(
            static function (BootstrapSuperAdmin $command) use (&$attempt, $outcome): void {
                $attempt = $command;
                if ($outcome === 'refusal') {
                    throw new StateConflict('Private issue for '.self::EMAIL);
                }

                if ($outcome === 'uncertain') {
                    throw new BootstrapCommitUncertainException($command->getUserId());
                }
            }
        );
        $tester = new CommandTester(new BootstrapSuperAdminCommand($bus, SystemId::generate()));

        self::assertSame($status, $tester->execute(['email' => self::EMAIL, '--confirm' => true]));
        self::assertInstanceOf(BootstrapSuperAdmin::class, $attempt);
        self::assertSame(self::EMAIL, $attempt->getEmail()->canonical());
        self::assertSame(self::SYSTEM, $attempt->getSystemId()->toString());
        self::assertStringContainsString(
            'Bootstrap User ID: '.$attempt->getUserId()->toString(),
            $tester->getDisplay()
        );
        self::assertStringContainsString($message, $tester->getDisplay());
        self::assertStringNotContainsString(self::EMAIL, $tester->getDisplay());
    }

    /**
     * Invalid or unconfirmed recovery does not read or write account state.
     *
     * @param array<string, bool|string> $args
     */
    #[DataProvider('invalidRecoveryInput')]
    public function testInvitationRejectsInvalidInput(array $args, string $hint): void
    {
        $queries = $this->createMock(QueryBus::class);
        $commands = $this->createMock(SynchronousCommandBus::class);
        $queries->expects(self::never())->method('fetch');
        $commands->expects(self::never())->method('execute');
        $tester = new CommandTester(new BootstrapInvitationCommand($queries, $commands, SystemId::generate()));

        self::assertSame(2, $tester->execute($args));
        self::assertStringContainsString($hint, $tester->getDisplay());
    }

    /** @return iterable<string, array{array<string, bool|string>, string}> */
    public static function invalidRecoveryInput(): iterable
    {
        yield 'missing User ID' => [[], 'access:bootstrap:invitation USER_ID'];
        yield 'no confirmation' => [[
            'user_id'     => UserId::generate()->toString(),
            'operation'   => 'retry',
            'delivery_id' => ActivationDeliveryId::generate()->toString()
        ], 'DELIVERY_ID --confirm'];
        yield 'invalid identity' => [['user_id' => 'not-a-uuid'], 'Expected valid User'];
    }

    /**
     * Inspection keeps current state separate from historical evidence; recovery passes the requested ID unchanged.
     */
    #[DataProvider('invitationOutcomes')]
    public function testInvitationReportsSafeOutcomes(string $case, int $exit, string $message): void
    {
        $user = UserId::generate();
        $currentDelivery = ActivationDeliveryId::generate();
        $requestedDelivery = $case === 'stale' ? ActivationDeliveryId::generate() : $currentDelivery;
        $at = new DateTimeImmutable('2026-01-01T00:00:00Z');
        $view = new UserView($user, EmailAddress::fromString(self::EMAIL), UserState::PENDING_ACTIVATION, [], $at, $at);
        $invitation = new InvitationDeliveryStatusView(
            $user,
            CredentialDeliveryStatus::PERMANENT_FAILURE,
            $at,
            $currentDelivery,
            ActivationOrigin::PRIVATE_INVITATION,
            $case !== 'ordinary'
        );
        $queries = $this->createMock(QueryBus::class);
        $queries->expects($case === 'wrong User view' ? self::once() : self::exactly(2))->method('fetch')
            ->willReturnCallback(static function (GetUserById|FindInvitationDeliveryStatus $query) use (
                $user,
                $case,
                $view,
                $invitation
            ): mixed {
                self::assertTrue($query->getUserId()->equals($user));

                return match (true) {
                    $query instanceof GetUserById => match ($case) {
                        'absent' => throw new ResourceNotFound('Private storage detail'),
                        'wrong User view' => null,
                        default => $view
                    },
                    $case === 'absent' => new CredentialDeliveryAbsent(),
                    $case === 'wrong invitation view' => null,
                    default => $invitation
                };
            });
        $actor = SystemId::generate();
        $commands = $this->createMock(SynchronousCommandBus::class);
        $operation = match ($case) {
            'retry' => 'retry',
            'resend', 'stale', 'ordinary' => 'resend',
            default => null
        };
        if ($operation !== null && $case !== 'ordinary') {
            $expected = match ($operation) {
                'retry' => new RetryInvitationDelivery($actor, $user, $requestedDelivery),
                default => new ResendInvitationDelivery($actor, $user, $requestedDelivery)
            };
            $dispatch = $commands->expects(self::once())->method('execute')->with($expected);
            if ($case === 'stale') {
                $dispatch->willThrowException(new StateConflict('Private storage detail'));
            }
        } else {
            $commands->expects(self::never())->method('execute');
        }

        $tester = new CommandTester(new BootstrapInvitationCommand($queries, $commands, $actor));
        $args = $operation === null ? [] : [
            'operation'   => $operation,
            'delivery_id' => $requestedDelivery->toString(),
            '--confirm'   => true
        ];
        self::assertSame($exit, $tester->execute(['user_id' => $user->toString(), ...$args]));
        self::assertStringContainsString($message, $tester->getDisplay());
        self::assertStringNotContainsString(self::EMAIL, $tester->getDisplay());
        self::assertStringNotContainsString('Private storage detail', $tester->getDisplay());
        if ($case === 'current') {
            self::assertStringContainsString($currentDelivery->toString(), $tester->getDisplay());
            self::assertStringContainsString('not a historical bootstrap receipt', $tester->getDisplay());
        }
    }

    /** @return iterable<string, array{string, int, string}> */
    public static function invitationOutcomes(): iterable
    {
        yield 'current' => ['current', 0, 'Current User state: pending_activation'];
        yield 'absent' => ['absent', 0, 'Current invitation: absent'];
        yield 'retry' => ['retry', 0, 'Invitation recovery committed'];
        yield 'resend' => ['resend', 0, 'Invitation recovery committed'];
        yield 'stale' => ['stale', 1, 'Invitation recovery refused'];
        yield 'ordinary' => ['ordinary', 1, 'Invitation recovery refused'];
        yield 'wrong User view' => ['wrong User view', 1, 'Invitation operation unconfirmed'];
        yield 'wrong invitation view' => ['wrong invitation view', 1, 'Invitation operation unconfirmed'];
    }

    /** @return iterable<string, array{string, int, string}> */
    public static function outcomes(): iterable
    {
        yield 'pending' => ['prepared', 0, 'Pending Super Admin prepared.'];
        yield 'ineligible' => ['refusal', 1, 'Bootstrap setup is closed'];
        yield 'uncertain' => ['uncertain', 1, 'access:bootstrap:invitation with the User ID'];
    }
}
