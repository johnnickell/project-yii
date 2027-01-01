<?php

declare(strict_types=1);

namespace App\Tests\Fixture;

use App\Adapter\Console\DeliverInvitationsCommand;
use App\Adapter\Persistence\Account\AccountSql;
use App\Adapter\Persistence\Account\Repository\SqlActivationGrantRepository;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetGrantRepository;
use Fight\Common\Application\Messaging\Command\CommandBus;
use Symfony\Component\Console\Tester\CommandTester;

/**
 * Trait InvitationWorkerFixture
 */
trait InvitationWorkerFixture
{
    /**
     * Runs the invitation scan with a selectable database boundary and no reset work
     */
    private function invitationWorker(AccountSql $sql, Clock $clock, CommandBus $bus): CommandTester
    {
        return new CommandTester(new DeliverInvitationsCommand(
            $sql,
            $clock,
            new SqlActivationGrantRepository($sql),
            $bus,
            $this->createStub(PasswordResetGrantRepository::class)
        ));
    }
}
