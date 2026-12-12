<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Persistence;

use App\Adapter\Persistence\Account\AccountAttemptBudget;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\Common\Application\Error\Exception\RateLimitExceeded;
use Fight\Common\Domain\Value\Internet\EmailAddress;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use Yiisoft\Db\Driver\Pdo\PdoConnectionInterface;

/**
 * Class AccountAttemptBudgetTest
 */
#[CoversClass(AccountAttemptBudget::class)]
final class AccountAttemptBudgetTest extends AccountDatabaseTestCase
{
    /**
     * Refuses to open storage for a missing native peer
     */
    public function testPeerIsRequiredBeforeCharging(): void
    {
        $db = $this->createMock(PdoConnectionInterface::class);
        $db->expects(self::never())->method('createCommand');
        $this->expectException(RateLimitExceeded::class);
        $this->budget($db)->admit('activate', null);
    }

    /**
     * Refuses to charge alongside an active business transaction
     */
    public function testBusinessTransactionCannotActAsBudgetConnection(): void
    {
        [$db, $sql] = $this->database();
        $sql->expects(self::never())->method('execute');
        $this->expectException(LogicException::class);
        $this->budget($db)->allows(EmailAddress::fromString('member@example.test'));
    }

    /**
     * Returns only generic allowance, not an email-specific retry hint to the account lifecycle
     */
    public function testCanonicalEmailLimitIsNotASeparateWireError(): void
    {
        [$db, $sql] = $this->database(false);
        $sql->expects(self::exactly(2))->method('queryScalar')->willReturnOnConsecutiveCalls(
            false,
            self::time()->getTimestamp() - 875
        );
        $budget = $this->budget($db);
        $email = EmailAddress::fromString('member@example.test');

        self::assertTrue($budget->allows($email));
        self::assertFalse($budget->allows($email));
    }

    /**
     * Exposes only the remaining rolling delay when the trusted peer is over budget
     */
    public function testPeerBudgetReportsRemainingWindow(): void
    {
        [$db, $sql] = $this->database(false);
        $sql->expects(self::exactly(2))->method('queryScalar')->willReturnOnConsecutiveCalls(
            false,
            self::time()->getTimestamp() - 875
        );
        try {
            $this->budget($db)->admit('activate', '192.0.2.13');
            self::fail('Expected the trusted peer budget to refuse.');
        } catch (RateLimitExceeded $refused) {
            self::assertSame(25, $refused->retryDelaySeconds());
        }
    }

    /**
     * Returns the budget adapter on the supplied isolated connection
     */
    private function budget(PdoConnectionInterface $db): AccountAttemptBudget
    {
        $clock = $this->createStub(Clock::class);
        $clock->method('now')->willReturn(self::time());

        return new AccountAttemptBudget(static fn (): PdoConnectionInterface => $db, $clock, str_repeat('a', 64));
    }
}
