<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Persistence;

use App\Adapter\Console\FirstAdministratorCommand;
use App\Adapter\Persistence\Account\AccountSchemaUnavailable;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Class FirstAdministratorCommandTest
 */
#[CoversClass(FirstAdministratorCommand::class)]
final class FirstAdministratorCommandTest extends TestCase
{
    /**
     * An absent or mismatching confirmation never reaches the bootstrap write boundary
     *
     * @param array<string, string> $arguments
     */
    #[DataProvider('unconfirmedInputs')]
    public function testRefusesUnconfirmedIdentity(array $arguments): void
    {
        $called = false;
        $command = new CommandTester(new FirstAdministratorCommand(static function () use (&$called): void {
            $called = true;
        }));

        self::assertSame(2, $command->execute($arguments));
        self::assertFalse($called);
    }

    /**
     * Reports an actionable schema prerequisite for confirmed operators
     */
    public function testReportsSchemaPrerequisite(): void
    {
        $command = new CommandTester(new FirstAdministratorCommand(static function (): void {
            throw new AccountSchemaUnavailable('Run account:migrate.');
        }));
        $input = ['email' => 'admin@example.test', '--confirm-email' => 'admin@example.test'];

        self::assertSame(1, $command->execute($input));
        self::assertStringContainsString('account:migrate', $command->getDisplay());
    }

    /**
     * Returns operator input scenarios that must never write
     *
     * @return iterable<string, array{array<string, string>}>
     */
    public static function unconfirmedInputs(): iterable
    {
        yield 'missing confirmation' => [['email' => 'admin@example.test']];
        yield 'different recipient' => [['email' => 'admin@example.test', '--confirm-email' => 'other@example.test']];
        yield 'malformed recipient' => [['email' => 'invalid', '--confirm-email' => 'invalid']];
    }
}
