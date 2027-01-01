<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Persistence;

use App\Adapter\Console\DeliverInvitationsCommand;
use App\Adapter\HttpsOrigin;
use App\Adapter\Mail\Account\MailpitInvitationProvider;
use App\Adapter\Persistence\Account\AccountMigrations;
use App\Adapter\Persistence\Account\AccountSql;
use App\Adapter\Persistence\Account\LocalInvitationCredentials;
use App\Adapter\Persistence\Account\Repository\SqlActivationGrantRepository;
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
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\EncryptedCredentialMaterial;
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
use Yiisoft\Db\Driver\Pdo\PdoCommandInterface;
use Yiisoft\Db\Driver\Pdo\PdoConnectionInterface;

/**
 * Class InvitationDeliveryTest
 */
#[CoversClass(DeliverInvitationsCommand::class)]
#[CoversClass(SqlActivationGrantRepository::class)]
#[CoversClass(LocalInvitationCredentials::class)]
#[CoversClass(MailpitInvitationProvider::class)]
#[CoversClass(HttpsOrigin::class)]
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
    public function testWorkerReportsDurableOutcome(
        bool $exact,
        bool $expired,
        bool $recorded,
        int $exit,
        bool $marked = true
    ): void {
        [, $command] = $this->database();
        $db = $this->createStub(PdoConnectionInterface::class);
        $db->method('createCommand')->willReturnCallback(static function (string $statement) use (
            $command
        ): PdoCommandInterface {
            if (str_contains($statement, 'JOIN account_bootstrap_evidence')) {
                self::assertStringContainsString('b.user_id = g.user_id AND b.marked = g.bootstrap', $statement);
                self::assertStringContainsString('g.bootstrap OR b.delivery_id = g.delivery_id', $statement);
                self::assertStringContainsString('newer.generation > g.generation', $statement);
            }

            return $command;
        });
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
            'synthetic ciphertext',
            bootstrap: $marked
        );
        $id = $grant->getDelivery()->getId();
        $scan = [[
            'delivery_id' => $id->toString(),
            'user_id'     => $userId->toString(),
            'revision'    => 0,
            'status'      => 'pending',
            'eligible'    => $time->format(DATE_ATOM),
            'expires_at'  => $expiry->format(DATE_ATOM)
        ]];
        $clock = $this->createStub(Clock::class);
        $at = $expired ? $expiry : $time;
        $clock->method('now')->willReturn($at);
        $claim = CredentialDeliveryClaimToken::generate();
        $result = match (true) {
            !$recorded => $grant,
            $expired => $grant->expireDeliveryAt($at),
            default => $grant->claimDelivery($claim, $time, $expiry)->confirmDelivery($claim, $time)
        };
        $command->method('queryAll')->willReturnOnConsecutiveCalls(
            $expired ? $scan : [],
            $expired ? [] : $scan,
            $exact ? [['system_id' => $actorId->toString()]] : [],
            $recorded ? [[
                ...$scan[0],
                'bootstrap'       => $marked,
                'id'              => $result->getId()->toString(),
                'origin'          => ActivationOrigin::PRIVATE_INVITATION->value,
                'credential_hash' => $result->getCredentialHash(),
                'email'           => $result->getDelivery()->getEmail()->canonical(),
                'due_at'          => $time->format(DATE_ATOM),
                'status'          => $result->getDelivery()->getStatus()->value,
                'attempts'        => $result->getDelivery()->getAttemptCount(),
                'claim_token'     => null,
                'ciphertext'      => null,
                'claimed_at'      => null,
                'lease_until'     => null,
                'last_attempt_at' => null,
                'last_outcome_at' => null,
                'last_failure'    => null
            ]] : []
        );
        $bus = $this->createMock(SynchronousCommandBus::class);
        $expires = new ExpireInvitationDelivery($actorId, $userId, $id, $at);
        $deliver = new DeliverUserInvitation($actorId, $userId, $id);
        $bus->expects($exact ? self::once() : self::never())->method('execute')->with($expired ? $expires : $deliver);
        $resets = $this->createStub(PasswordResetGrantRepository::class);
        $grants = new SqlActivationGrantRepository($sql);
        $worker = new CommandTester(new DeliverInvitationsCommand($sql, $clock, $grants, $bus, $resets));

        self::assertSame($exit, $worker->execute([]));
    }

    /**
     * Returns delivery and disagreement scenarios
     *
     * @return iterable<string, array{bool, bool, bool, int, 4?: bool}>
     */
    public static function scanOutcomes(): iterable
    {
        yield 'marked current generation delivered' => [true, false, true, 0];
        yield 'migrated unmarked original delivered' => [true, false, true, 0, false];
        yield 'not yet delivered' => [true, false, false, 1];
        yield 'stale discovery' => [false, false, false, 1];
        yield 'retired' => [true, true, true, 0];
        yield 'not yet retired' => [true, true, false, 1];
    }
}
