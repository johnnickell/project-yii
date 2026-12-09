<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Account;

use DateTimeImmutable;
use DateTimeZone;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;

/**
 * Class UtcClock
 *
 * Reconciliation and its audit share one UTC operation time.
 */
final readonly class UtcClock implements Clock
{
    /** @inheritDoc */
    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('now', new DateTimeZone('UTC'));
    }
}
