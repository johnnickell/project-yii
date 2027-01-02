<?php

declare(strict_types=1);

namespace App\Adapter\Http\Responder\Api;

use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Adapter\Http\Psr17\JSendResponseFactory;
use Fight\Common\Application\Http\JSend\JSendEnvelope;
use Psr\Http\Message\ResponseInterface;

/**
 * Class InvitationResponder
 */
final readonly class InvitationResponder
{
    /**
     * Constructs InvitationResponder
     */
    public function __construct(private JSendResponseFactory $responses)
    {
    }

    /**
     * Returns an acknowledgement of recording, not delivery
     */
    public function respond(UserId $userId): ResponseInterface
    {
        return $this->responses->fromEnvelope(JSendEnvelope::success(new ApiResponseData([
            'user_id' => $userId->toString()
        ])), 200);
    }

    /**
     * Returns the requested identity without making a claim about commit
     */
    public function uncertain(UserId $userId): ResponseInterface
    {
        return $this->responses->fromEnvelope(JSendEnvelope::error(
            'The invitation may have been recorded. Do not resubmit automatically.',
            new ApiResponseData(['user_id' => $userId->toString()])
        ), 500);
    }
}
