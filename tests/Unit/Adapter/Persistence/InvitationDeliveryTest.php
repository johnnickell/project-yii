<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Persistence;

use App\Adapter\Account\AccountOrigin;
use App\Adapter\Console\DeliverInvitationsCommand;
use App\Adapter\Mail\Account\MailpitInvitationProvider;
use App\Adapter\Persistence\Account\AccountMigrations;
use App\Adapter\Persistence\Account\AccountSql;
use App\Adapter\Persistence\Account\LocalInvitationCredentials;
use App\Adapter\Persistence\Account\Repository\SqlActivationGrantRepository;
use App\Adapter\Persistence\Account\Repository\SqlFirstAdministratorReservationStore;
use App\Adapter\Persistence\Account\Repository\SqlUserRepository;
use Fight\AccessControl\Application\AccessControl\CredentialDelivery\Service\CredentialDeliveryInvocation;
use Fight\AccessControl\Application\AccessControl\CredentialDelivery\Service\CredentialDeliveryOutcome;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationCredential;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrant;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrantRepository;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationOrigin;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Command\DeliverUserInvitation;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Command\ExpireInvitationDelivery;
use Fight\AccessControl\Domain\AccessControl\Audit\SystemId;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDeliveryClaimToken;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDeliveryStatus;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\DueCredentialDelivery;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\EncryptedCredentialMaterial;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\ExpiredCredentialDelivery;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetGrantRepository;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Application\Messaging\Command\SynchronousCommandBus;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;

/**
 * Class InvitationDeliveryTest
 */
#[CoversClass(DeliverInvitationsCommand::class)]
#[CoversClass(LocalInvitationCredentials::class)]
#[CoversClass(MailpitInvitationProvider::class)]
#[CoversClass(AccountOrigin::class)]
final class InvitationDeliveryTest extends AccountDatabaseTestCase
{
    /**
     * A fresh cipher with the original key resumes work without exposing plaintext in storage
     */
    public function testCredentialSurvivesRestartWithSameKey(): void
    {
        $read = static fn (): string => str_repeat('a', 64)."\n";
        $cipher = new LocalInvitationCredentials($read);
        $credential = $cipher->generate()->toString();
        $encrypted = $cipher->encrypt($credential);

        self::assertNotSame($encrypted, $cipher->encrypt($credential));
        self::assertSame($credential, new LocalInvitationCredentials($read)->decrypt(
            EncryptedCredentialMaterial::fromString($encrypted)
        ));
    }

    /**
     * Refuses corrupted material or a missing/replaced key rather than returning a credential
     */
    #[DataProvider('badMaterials')]
    public function testCipherRejectsUntrustedMaterial(string $case): void
    {
        $cipher = new LocalInvitationCredentials(static fn (): string => str_repeat('a', 64));
        $this->expectException(LogicException::class);
        if ($case === 'missing') {
            new LocalInvitationCredentials(static fn (): false => false)->encrypt('synthetic');

            return;
        }

        $value = match ($case) {
            'malformed' => 'invalid',
            'short' => 'abcd',
            default => new LocalInvitationCredentials(static fn (): string => str_repeat('b', 64))->encrypt('synthetic')
        };
        $cipher->decrypt(EncryptedCredentialMaterial::fromString($value));
    }

    /**
     * Returns invalid custody cases
     *
     * @return iterable<string, array{string}>
     */
    public static function badMaterials(): iterable
    {
        yield 'bad encoding' => ['malformed'];
        yield 'too short' => ['short'];
        yield 'missing key' => ['missing'];
        yield 'different key' => ['different'];
    }

    /**
     * Sends only the configured private-invitation origin with a generation-stable message ID
     */
    public function testLocalProviderDoesNotSendOtherOrigins(): void
    {
        $mailer = $this->createMock(MailerInterface::class);
        $email = EmailAddress::fromString('admin@example.test');
        $user = UserId::generate();
        $at = self::time();
        $credential = 'test+fragment&value';
        $grant = ActivationGrant::issue(
            ActivationOrigin::PRIVATE_INVITATION,
            $user,
            ActivationCredential::fromString($credential),
            $at,
            $at->modify('+1 day'),
            $email,
            'synthetic ciphertext'
        )->claimDelivery(CredentialDeliveryClaimToken::generate(), $at, $at->modify('+1 minute'));
        $delivery = $grant->getDelivery()->getId();
        $id = $delivery->toString();
        $grants = $this->createMock(ActivationGrantRepository::class);
        $grants->expects(self::exactly(2))->method('getByDeliveryId')->with($delivery)->willReturn($grant);
        $link = 'https://yii.example.test/activate#user_id='.$user->toString().'&credential=test%2Bfragment%26value';
        $messageId = '<'.$id.'@example.test>';
        $matches = static function (Email $mail) use ($messageId, $link): bool {
            self::assertSame($messageId, $mail->getHeaders()->get('Message-ID')?->getBodyAsString());
            self::assertSame('admin@example.test', $mail->getTo()[0]->getAddress());
            self::assertStringEndsWith($link, (string) $mail->getTextBody());

            return true;
        };
        $mailer->expects(self::once())->method('send')->with(self::callback($matches));
        $provider = new MailpitInvitationProvider($mailer, $grants, 'https://yii.example.test');

        $registration = new CredentialDeliveryInvocation(
            'activation',
            'fixture-delivery',
            $email,
            'synthetic',
            ActivationOrigin::REGISTRATION
        );
        $invitation = new CredentialDeliveryInvocation(
            'activation',
            $id,
            $email,
            $credential,
            ActivationOrigin::PRIVATE_INVITATION
        );
        self::assertSame(CredentialDeliveryOutcome::PERMANENT_FAILURE, $provider->deliver($registration));
        self::assertSame(CredentialDeliveryOutcome::PERMANENT_FAILURE, $provider->deliver(
            new CredentialDeliveryInvocation(
                'activation',
                $id,
                $email,
                'wrong fixture',
                ActivationOrigin::PRIVATE_INVITATION
            )
        ));
        self::assertSame(CredentialDeliveryOutcome::DELIVERED, $provider->deliver($invitation));
    }

    /**
     * Never sends a link when the exact HTTPS origin is not configured
     */
    public function testMailRequiresConfiguredHttpsOrigin(): void
    {
        $this->expectException(LogicException::class);
        new MailpitInvitationProvider(
            $this->createStub(MailerInterface::class),
            $this->createStub(ActivationGrantRepository::class),
            'http://yii.example.test'
        );
    }

    /**
     * Reports delivery only from the committed outcome and refuses a stale discovery before dispatch
     */
    #[DataProvider('scanOutcomes')]
    public function testWorkerReportsDurableOutcome(string $phase, bool $expired, bool $recorded, int $exit): void
    {
        [$db, $command] = $this->database();
        $sql = new AccountSql($db);
        $command->method('queryScalar')->willReturnOnConsecutiveCalls(true, AccountMigrations::LATEST);
        $time = self::time();
        $expiry = $time->modify('+1 day');
        $userId = UserId::generate();
        $actorId = SystemId::generate();
        $grant = ActivationGrant::issue(
            ActivationOrigin::PRIVATE_INVITATION,
            $userId,
            ActivationCredential::fromString('synthetic'),
            $time,
            $expiry,
            EmailAddress::fromString('admin@example.test'),
            'synthetic ciphertext'
        );
        $id = $grant->getDelivery()->getId();
        $command->method('queryAll')->willReturn([[
            'phase'       => $phase,
            'delivery_id' => $id->toString(),
            'user_id'     => $userId->toString(),
            'actor_id'    => $actorId->toString(),
            'email'       => 'admin@example.test',
            'role_id'     => self::ROLE
        ]]);
        $clock = $this->createStub(Clock::class);
        $at = $expired ? $expiry : $time;
        $clock->method('now')->willReturn($at);
        $grants = $this->createMock(ActivationGrantRepository::class);
        $grants->expects(self::once())->method('findDue')->with($at, 25)->willReturn($expired ? [] : [
            new DueCredentialDelivery('activation', $id, $userId, $time, 0, CredentialDeliveryStatus::PENDING)
        ]);
        $grants->expects(self::once())->method('findExpired')->with($at, 25)->willReturn($expired ? [
            new ExpiredCredentialDelivery(
                'activation',
                $id,
                $userId,
                null,
                $expiry,
                0,
                CredentialDeliveryStatus::PENDING
            )
        ] : []);
        $claim = CredentialDeliveryClaimToken::generate();
        $result = match (true) {
            !$recorded => $grant,
            $expired => $grant->expireDeliveryAt($at),
            default => $grant->claimDelivery($claim, $time, $expiry)->confirmDelivery($claim, $time)
        };
        $complete = $phase === 'complete';
        $grants->expects($complete ? self::once() : self::never())
            ->method('getByDeliveryId')->with($id)->willReturn($result);
        $bus = $this->createMock(SynchronousCommandBus::class);
        $expire = new ExpireInvitationDelivery($actorId, $userId, $id, $at);
        $deliver = new DeliverUserInvitation($actorId, $userId, $id);
        $bus->expects($complete ? self::once() : self::never())->method('execute')->with($expired ? $expire : $deliver);
        $reservation = new SqlFirstAdministratorReservationStore(
            $sql,
            new SqlUserRepository($sql),
            new SqlActivationGrantRepository($sql)
        );
        $resets = $this->createStub(PasswordResetGrantRepository::class);
        $worker = new CommandTester(new DeliverInvitationsCommand($sql, $clock, $grants, $reservation, $bus, $resets));

        self::assertSame($exit, $worker->execute([]));
    }

    /**
     * Returns delivery and disagreement scenarios
     *
     * @return iterable<string, array{string, bool, bool, int}>
     */
    public static function scanOutcomes(): iterable
    {
        yield 'delivered' => ['complete', false, true, 0];
        yield 'not yet delivered' => ['complete', false, false, 1];
        yield 'bootstrap not complete' => ['invited', false, false, 1];
        yield 'retired' => ['complete', true, true, 0];
        yield 'not yet retired' => ['complete', true, false, 1];
    }
}
