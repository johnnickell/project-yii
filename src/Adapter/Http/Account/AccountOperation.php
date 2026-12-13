<?php

declare(strict_types=1);

namespace App\Adapter\Http\Account;

use Attribute;

/**
 * Class AccountOperation
 *
 * Private OpenAPI metadata for one matched account operation.
 */
#[Attribute(Attribute::TARGET_METHOD)]
final readonly class AccountOperation
{
    /**
     * Constructs AccountOperation
     *
     * Describes the response and admission contracts; Yii supplies the method, path and operation ID.
     *
     * @phpstan-param list<int> $failures
     * @phpstan-param list<int> $cookies
     */
    public function __construct(
        public string $summary,
        public ?string $result,
        public array $failures,
        public array $cookies = []
    ) {
    }
}
