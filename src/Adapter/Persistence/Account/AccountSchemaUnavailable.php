<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Account;

use RuntimeException;

/**
 * Class AccountSchemaUnavailable
 *
 * The installed schema is not ready for managed policy.
 */
final class AccountSchemaUnavailable extends RuntimeException
{
}
