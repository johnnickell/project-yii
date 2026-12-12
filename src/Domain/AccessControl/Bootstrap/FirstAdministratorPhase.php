<?php

declare(strict_types=1);

namespace App\Domain\AccessControl\Bootstrap;

/**
 * Enum FirstAdministratorPhase
 */
enum FirstAdministratorPhase: string
{
    case RESERVED = 'reserved';
    case INVITED = 'invited';
    case ASSIGNED = 'assigned';
    case COMPLETE = 'complete';
}
