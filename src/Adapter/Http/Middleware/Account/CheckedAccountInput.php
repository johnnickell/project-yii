<?php

declare(strict_types=1);

namespace App\Adapter\Http\Middleware\Account;

use Fight\Common\Application\Attribute\Validation;
use LogicException;
use Psr\Http\Message\ServerRequestInterface;
use SensitiveParameter;

/**
 * Class CheckedAccountInput
 *
 * Reads the input attached by the matched account mutation's admission hook.
 */
final class CheckedAccountInput
{
    /**
     * Fails closed before dispatch when validation did not run
     *
     * @return array<string, mixed>
     */
    public static function from(#[SensitiveParameter] ServerRequestInterface $request): array
    {
        $input = $request->getAttribute(Validation::class);
        if (!is_array($input)) {
            throw new LogicException('The matched mutation did not run its validation middleware.');
        }

        return $input;
    }
}
