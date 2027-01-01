<?php

declare(strict_types=1);

namespace App\Tests\Fixture;

use App\Adapter\Container\AccountConsoleProvider;
use App\Adapter\Persistence\Account\AccountMigrations;
use App\Adapter\Persistence\Account\AccountSql;
use App\Adapter\Persistence\Account\LocalInvitationCredentials;
use App\Adapter\Persistence\Account\PolicyTransaction;
use App\Adapter\Persistence\Account\Repository\SqlActivationGrantRepository;
use App\Adapter\Persistence\Account\Repository\SqlUserRepository;
use App\Adapter\Persistence\Account\UtcClock;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrant;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationOrigin;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Command\DeliverUserInvitation;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\Command\ResendInvitationDelivery;
use Fight\AccessControl\Domain\AccessControl\Audit\SystemId;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDeliveryClaimToken;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDeliveryStatus;
use Fight\AccessControl\Domain\AccessControl\User\User;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Application\Messaging\Command\SynchronousCommandBus;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Mailer\Mailer;
use Symfony\Component\Mailer\Transport\TransportInterface;
use Yiisoft\Db\Driver\Pdo\PdoConnectionInterface;
use Yiisoft\Di\Container;
use Yiisoft\Di\ContainerConfig;

/**
 * Class InvitationWorkerPostgresTest
 *
 * Runs explicitly in the disposable checkout's account profile, outside the default suites.
 */
#[CoversNothing]
final class InvitationWorkerPostgresTest extends TestCase
{
    use InvitationWorkerFixture;

    /**
     * Checks real PostgreSQL selection, exact worker dispatch and the immutable receipt
     */
    #[DataProvider('receiptKinds')]
    public function testWorkerSelectsReceiptGeneration(bool $marked): void
    {
        $root = dirname(__DIR__, 2);
        $db = AccountSql::connect(file_get_contents($root.'/var/postgresql.password'));
        $schema = 'invitation_fixture_'.bin2hex(random_bytes(8));
        $db->createCommand('CREATE SCHEMA '.$schema)->execute();
        try {
            $db->createCommand('SET search_path TO '.$schema)->execute();
            $migrations = new AccountMigrations(
                $db,
                static fn (string $name): string|false => file_get_contents($root.'/config/account-migrations/'.$name)
            );
            $migrations->migrate(AccountMigrations::LATEST);
            $this->checkWorker($db, $root, $marked);
        } finally {
            $db->createCommand('RESET search_path')->execute();
            $db->createCommand('DROP SCHEMA '.$schema.' CASCADE')->execute();
        }
    }

    /** @return iterable<string, array{bool}> */
    public static function receiptKinds(): iterable
    {
        yield 'marked receipt A selects successor B' => [true];
        yield 'migrated unmarked receipt selects original A' => [false];
    }

    /**
     * Stages the recorded invitation and runs recovery and worker delivery on the shared writer
     */
    private function checkWorker(PdoConnectionInterface $db, string $root, bool $marked): void
    {
        $testKey = bin2hex(random_bytes(32));
        $readFile = static fn (string $path): string|false => match ($path) {
            'var/invitation.key' => $testKey,
            default => file_get_contents($root.'/'.$path)
        };
        $provider = new AccountConsoleProvider($readFile, 'https://yii.example.test');
        $transport = $this->createMock(TransportInterface::class);
        $transport->expects(self::once())->method('send')->willReturn(null);
        $container = new Container(ContainerConfig::create()->withDefinitions([
            ...$provider->getDefinitions(),
            PdoConnectionInterface::class => $db,
            Mailer::class                 => new Mailer($transport)
        ]));
        $sql = $container->get(AccountSql::class);
        $grants = $container->get(SqlActivationGrantRepository::class);
        $clock = $container->get(UtcClock::class);
        $commands = $container->get(SynchronousCommandBus::class);
        $credentials = $container->get(LocalInvitationCredentials::class);
        $at = $clock->now();
        $actor = SystemId::generate();
        $user = UserId::generate();
        $email = EmailAddress::fromString('worker-fixture@example.test');
        $credential = $credentials->generate();
        $original = ActivationGrant::issue(
            ActivationOrigin::PRIVATE_INVITATION,
            $user,
            $credential,
            $at,
            $at->modify('+1 day'),
            $email,
            $credentials->encrypt($credential->toString()),
            bootstrap: $marked
        );
        $a = $original->getDelivery()->getId();
        $container->get(PolicyTransaction::class)->commitTransactional(static function () use (
            $sql,
            $grants,
            $actor,
            $user,
            $email,
            $at,
            $original,
            $a,
            $marked
        ): void {
            new SqlUserRepository($sql)->add(User::invite($user, $email, $at));
            self::assertTrue($grants->add($original));
            $sql->insert('account_bootstrap_evidence', [
                'system_id'   => $actor->toString(),
                'user_id'     => $user->toString(),
                'delivery_id' => $a->toString(),
                'occurred_at' => $at->format(DATE_ATOM),
                'marked'      => $marked
            ]);
            if ($marked) {
                $claim = CredentialDeliveryClaimToken::generate();
                $claimed = $original->claimDelivery($claim, $at, $at->modify('+1 minute'));
                self::assertTrue($grants->replace($original, $claimed));
                self::assertTrue($grants->replace($claimed, $claimed->failDeliveryPermanently($claim, $at)));
            }
        });
        $receipt = $sql->all('SELECT * FROM account_bootstrap_evidence');
        self::assertCount(1, $receipt);
        self::assertSame($a->toString(), $receipt[0]['delivery_id']);
        $expected = $a;
        if ($marked) {
            $commands->execute(new ResendInvitationDelivery($actor, $user, $a));
            $current = $grants->getLatestByUserId($user);
            self::assertNotNull($current);
            self::assertTrue($current->isBootstrap());
            $expected = $current->getDelivery()->getId();
            self::assertFalse($a->equals($expected));
            self::assertTrue($grants->getByDeliveryId($a)?->isRevoked());
        }

        $bus = $this->createMock(SynchronousCommandBus::class);
        $bus->expects(self::once())->method('execute')->with(new DeliverUserInvitation($actor, $user, $expected))
            ->willReturnCallback($commands->execute(...));
        $worker = $this->invitationWorker($sql, $clock, $bus);

        self::assertSame(0, $worker->execute([]), $worker->getDisplay());
        self::assertStringContainsString('1 eligible, 1 recorded as delivered', $worker->getDisplay());
        $delivered = $grants->getByDeliveryId($expected);
        self::assertSame(CredentialDeliveryStatus::DELIVERED, $delivered?->getDelivery()->getStatus());
        self::assertSame($receipt, $sql->all('SELECT * FROM account_bootstrap_evidence'));
    }
}
