<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Persistence;

use App\Adapter\Console\DeliverInvitationsCommand;
use App\Adapter\Mail\Account\MailpitPasswordResetProvider;
use App\Adapter\Persistence\Account\AccountMigrations;
use App\Adapter\Persistence\Account\AccountSql;
use App\Adapter\Persistence\Account\PasswordResetDeliveryClaim;
use App\Adapter\Persistence\Account\Repository\SqlActivationGrantRepository;
use App\Adapter\Persistence\Account\Repository\SqlFirstAdministratorReservationStore;
use App\Adapter\Persistence\Account\Repository\SqlUserRepository;
use Fight\AccessControl\Application\AccessControl\CredentialDelivery\Service\CredentialDeliveryInvocation;
use Fight\AccessControl\Application\AccessControl\CredentialDelivery\Service\CredentialDeliveryOutcome;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationDeliveryId;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDeliveryClaimToken;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDeliveryStatus;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\DueCredentialDelivery;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\ExpiredCredentialDelivery;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\Command\DeliverPasswordReset;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\Command\ExpirePasswordResetDelivery;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetCredential;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetGrant;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetGrantRepository;
use Fight\AccessControl\Domain\AccessControl\User\RecoveryAuthority;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\AccessControl\Domain\AccessControl\User\UserRepository;
use Fight\Common\Application\Error\Exception\StateConflict;
use Fight\Common\Application\Messaging\Command\CommandBus;
use Fight\Common\Domain\Messaging\Command\Command;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;

/**
 * Class PasswordResetDeliveryTest
 */
#[CoversClass(MailpitPasswordResetProvider::class)]
#[CoversClass(DeliverInvitationsCommand::class)]
#[CoversClass(AccountSql::class)]
final class PasswordResetDeliveryTest extends AccountDatabaseTestCase
{
    private const string ORIGIN = 'https://yii.example.test';
    private const string CREDENTIAL = 'Abcd4321-fixture-only-no-user-cred';

    /**
     * Refuses an unqualified origin before the provider can contact the mail service
     */
    public function testRequiresQualifiedOrigin(): void
    {
        [$db] = $this->database();
        $this->expectException(LogicException::class);
        new MailpitPasswordResetProvider(
            $this->createStub(MailerInterface::class),
            new AccountSql($db),
            $this->createStub(PasswordResetGrantRepository::class),
            $this->createStub(UserRepository::class),
            $this->clock(),
            false,
            new PasswordResetDeliveryClaim()
        );
    }

    /**
     * Captures only a live matching delivery and uses a fragment on the configured local origin
     */
    #[DataProvider('deliveryCases')]
    public function testOnlyCurrentClaimCanSend(string $case, bool $send): void
    {
        [$db, $command] = $this->database(false);
        $grant = self::grant();
        $token = CredentialDeliveryClaimToken::generate();
        $at = self::time();
        $claimed = $grant->claimDelivery($token, $at, $at->modify('+5 minutes'));
        $grants = $this->createStub(PasswordResetGrantRepository::class);
        $grants->method('getByDeliveryId')->willReturn($claimed);
        $grants->method('getLatestByUserId')->willReturn($case === 'obsolete' ? self::grant() : $claimed);
        $command->method('queryAll')->willReturnOnConsecutiveCalls([[
            'id'                      => self::ROLE,
            'email'                   => 'member@example.test',
            'state'                   => $case === 'disabled' ? 'disabled' : 'active',
            'created_at'              => $at->format(DATE_ATOM),
            'updated_at'              => $at->format(DATE_ATOM),
            'authentication_version'  => 1,
            'authentication_revision' => 1,
            'assignment_revision'     => 0,
            'password_hash'           => password_hash('fixture', PASSWORD_BCRYPT, ['cost' => 4])
        ]], []);
        $mailer = $this->createMock(MailerInterface::class);
        $mail = $mailer->expects($send ? self::once() : self::never())->method('send');
        if ($send) {
            $released = false;
            $command->method('queryScalar')->willReturnCallback(static function () use (&$released): bool {
                $released = true;

                return true;
            });
            $mail->willReturnCallback(static function (Email $message) use (&$released): void {
                self::assertTrue($released, 'The writer lock must be released before mail is sent.');
                self::assertStringContainsString(
                    self::ORIGIN.'/reset-password/complete#user_id='.self::ROLE.'&credential=',
                    $message->getTextBody() ?? ''
                );
                self::assertSame('member@example.test', $message->getTo()[0]->getAddress());
            });
        }

        $deliveryClaim = new PasswordResetDeliveryClaim();
        $deliveryClaim->record(match ($case) {
            'another claim' => CredentialDeliveryClaimToken::generate(),
            'no claim'      => null,
            default         => $token
        });
        $accountWriter = new AccountSql($db);
        $provider = new MailpitPasswordResetProvider(
            $mailer,
            $accountWriter,
            $grants,
            new SqlUserRepository($accountWriter),
            $this->clock(),
            self::ORIGIN,
            $deliveryClaim
        );
        $outcome = $provider->deliver(new CredentialDeliveryInvocation(
            $case === 'wrong purpose' ? 'email_change' : 'password_reset',
            $claimed->getDelivery()->getId()->toString(),
            $claimed->getDelivery()->getEmail(),
            self::CREDENTIAL,
            null
        ));
        $expected = $send ? CredentialDeliveryOutcome::DELIVERED : CredentialDeliveryOutcome::PERMANENT_FAILURE;
        self::assertSame($expected, $outcome);
    }

    /** @return iterable<string, array{string, bool}> */
    public static function deliveryCases(): iterable
    {
        yield 'current' => ['current', true];
        yield 'different claim' => ['another claim', false];
        yield 'no claim from this attempt' => ['no claim', false];
        yield 'wrong purpose' => ['wrong purpose', false];
        yield 'obsolete' => ['obsolete', false];
        yield 'inactive now' => ['disabled', false];
    }

    /**
     * Dispatches at most one page per reset work type and skips conflicts without sending them again
     */
    #[DataProvider('workerCases')]
    public function testWorkerUsesExactReleasedCommands(string $case, int $exit): void
    {
        [$db, $query] = $this->database();
        $query->method('queryScalar')->willReturnOnConsecutiveCalls(true, AccountMigrations::LATEST);
        $query->method('queryAll')->willReturn([]);
        $sql = new AccountSql($db);
        $at = self::time();
        $grant = self::grant();
        $id = $grant->getDelivery()->getId();
        $user = $grant->getUserId();
        $resets = $this->createMock(PasswordResetGrantRepository::class);
        $expired = $grant->expireDeliveryAt($grant->getExpiresAt());
        $pending = CredentialDeliveryStatus::PENDING;
        $expiry = new ExpiredCredentialDelivery('password_reset', $id, $user, null, $at, 0, $pending);
        $resets->expects(self::once())->method('findExpired')->with($at, 25)
            ->willReturn($case === 'expiry' ? [$expiry] : []);
        $resets->expects(self::once())->method('findDue')->with($at, 25)->willReturn($case === 'expiry' ? [] : [
            new DueCredentialDelivery(
                $case === 'foreign' ? 'activation' : 'password_reset',
                $case === 'foreign' ? ActivationDeliveryId::generate() : $id,
                $user,
                $at,
                0,
                CredentialDeliveryStatus::PENDING
            )
        ]);
        $resets->method('getByDeliveryId')->willReturn($expired);
        $bus = $this->createMock(CommandBus::class);
        $calls = $bus->expects($case === 'foreign' ? self::never() : self::once())->method('execute');
        if ($case !== 'foreign') {
            $calls->with(self::callback(static function (Command $command) use ($case, $id): bool {
                if ($case === 'expiry') {
                    return $command instanceof ExpirePasswordResetDelivery
                        && $command->getPasswordResetDeliveryId()->equals($id);
                }

                return $command instanceof DeliverPasswordReset && $command->getPasswordResetDeliveryId()->equals($id);
            }));
        }

        if ($case === 'conflict') {
            $calls->willThrowException(new StateConflict());
        }

        $invitations = new SqlActivationGrantRepository($sql);
        $reservation = new SqlFirstAdministratorReservationStore($sql, new SqlUserRepository($sql), $invitations);
        $command = new DeliverInvitationsCommand($sql, $this->clock(), $invitations, $reservation, $bus, $resets);
        $worker = new CommandTester($command);
        self::assertSame($exit, $worker->execute([]));
    }

    /** @return iterable<string, array{string, int}> */
    public static function workerCases(): iterable
    {
        yield 'expire' => ['expiry', 0];
        yield 'attempt due' => ['due', 1];
        yield 'skip conflict' => ['conflict', 1];
        yield 'refuse wrong id type' => ['foreign', 1];
    }

    /**
     * Returns one issued fixture without real credential material
     */
    private static function grant(): PasswordResetGrant
    {
        return PasswordResetGrant::issue(
            UserId::fromString(self::ROLE),
            PasswordResetCredential::fromString(self::CREDENTIAL),
            self::time(),
            self::time()->modify('+1 hour'),
            EmailAddress::fromString('member@example.test'),
            'synthetic-ciphertext',
            new RecoveryAuthority(1, 0)
        );
    }

    /**
     * Returns the fixed request and delivery clock
     */
    private function clock(): Clock
    {
        $clock = $this->createStub(Clock::class);
        $clock->method('now')->willReturn(self::time());

        return $clock;
    }
}
