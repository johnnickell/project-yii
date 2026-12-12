<?php

declare(strict_types=1);

namespace App\Adapter\Http\Responder\Api;

use Fight\Common\Application\Http\JSend\JSendEnvelope;
use Fight\Common\Domain\Type\Arrayable;

/**
 * Class AccountResponse
 *
 * Holds allowlisted output for the shared JSend response factory.
 */
final readonly class AccountResponse implements Arrayable
{
    /**
     * Constructs AccountResponse
     *
     * @param array<string, mixed> $data
     */
    public function __construct(private array $data)
    {
    }

    /**
     * Creates the shared JSON envelope for a protocol error with a fixed public message
     */
    public static function failure(string $message): JSendEnvelope
    {
        return JSendEnvelope::fail(new self(['message' => $message]));
    }

    /** @inheritDoc */
    public function toArray(): array
    {
        return $this->data;
    }
}
