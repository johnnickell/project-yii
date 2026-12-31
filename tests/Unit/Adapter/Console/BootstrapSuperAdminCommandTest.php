<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Console;

use App\Adapter\Console\BootstrapSuperAdminCommand;
use Fight\AccessControl\Domain\AccessControl\Bootstrap\Command\BootstrapSuperAdmin;
use Fight\AccessControl\Domain\AccessControl\Bootstrap\Exception\BootstrapCommitUncertainException;
use Fight\Common\Application\Error\Exception\StateConflict;
use Fight\Common\Application\Messaging\Command\SynchronousCommandBus;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Class BootstrapSuperAdminCommandTest
 */
#[CoversClass(BootstrapSuperAdminCommand::class)]
final class BootstrapSuperAdminCommandTest extends TestCase
{
    private const string EMAIL = 'example-admin@example.test';
    private const string SYSTEM = '00000000-0000-0000-0000-000000000000';

    /**
     * Refuses invalid or unconfirmed input before dispatch without revealing the mailbox
     *
     * @phpstan-param array<string, string> $options
     */
    #[DataProvider('refusals')]
    public function testAdmissionRefuses(string $email, array $options, string|false $system, int $exit): void
    {
        $bus = $this->createMock(SynchronousCommandBus::class);
        $bus->expects(self::never())->method('execute');
        $tester = new CommandTester(new BootstrapSuperAdminCommand($bus, static fn (): string|false => $system));

        self::assertSame($exit, $tester->execute(['email' => $email, ...$options]));
        self::assertStringNotContainsString($email, $tester->getDisplay());
        self::assertStringNotContainsString('User ID', $tester->getDisplay());
    }

    /** @return iterable<string, array{string, array<string, string>, string|false, int}> */
    public static function refusals(): iterable
    {
        yield 'missing confirmation' => [self::EMAIL, [], self::SYSTEM, 2];
        yield 'invalid address' => ['not-an-address', ['--confirm-email' => 'not-an-address'], self::SYSTEM, 2];
        yield 'invalid option' => [self::EMAIL, ['--bad-email' => self::EMAIL], self::SYSTEM, 2];
        yield 'missing system identity' => [self::EMAIL, ['--confirm-email' => self::EMAIL], false, 1];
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
        $tester = new CommandTester(new BootstrapSuperAdminCommand($bus, static fn (): string => self::SYSTEM));

        self::assertSame($status, $tester->execute(['email' => self::EMAIL, '--confirm-email' => self::EMAIL]));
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

    /** @return iterable<string, array{string, int, string}> */
    public static function outcomes(): iterable
    {
        yield 'pending' => ['prepared', 0, 'Pending Super Admin prepared.'];
        yield 'ineligible' => ['refusal', 1, 'bootstrap refused'];
        yield 'uncertain' => ['uncertain', 1, 'Inspect this User ID'];
    }
}
