<?php

declare(strict_types=1);

namespace App\Adapter\Http;

use Attribute;

/**
 * Class ApiOperation
 *
 * Private OpenAPI metadata for one matched operation.
 */
#[Attribute(Attribute::TARGET_METHOD)]
final readonly class ApiOperation
{
    /**
     * Constructs ApiOperation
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
