<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Account;

use Fight\AccessControl\Application\AccessControl\CredentialDelivery\Service\CredentialDeliveryInvocation;
use Fight\AccessControl\Application\AccessControl\CredentialDelivery\Service\CredentialDeliveryOutcome;
use Fight\AccessControl\Application\AccessControl\CredentialDelivery\Service\CredentialDeliveryProvider;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationOrigin;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;

/**
 * Class MailpitInvitationProvider
 *
 * Local capture only. The message ID stays stable across a lost provider acknowledgment.
 */
final readonly class MailpitInvitationProvider implements CredentialDeliveryProvider
{
    /**
     * Constructs MailpitInvitationProvider
     */
    public function __construct(private MailerInterface $mailer)
    {
    }

    /** @inheritDoc */
    public function deliver(CredentialDeliveryInvocation $invocation): CredentialDeliveryOutcome
    {
        if ($invocation->getActivationOrigin() !== ActivationOrigin::PRIVATE_INVITATION) {
            return CredentialDeliveryOutcome::PERMANENT_FAILURE;
        }

        $body = "You have a pending administrator invitation.\n\nActivation credential: ";
        $mail = new Email()->from('account@example.test')->to($invocation->getEmail()->canonical())
            ->subject('Your administrator invitation')->text($body.$invocation->getCredential());
        $mail->getHeaders()->addIdHeader('Message-ID', $invocation->getIdempotencyId().'@example.test');
        $this->mailer->send($mail);

        return CredentialDeliveryOutcome::DELIVERED;
    }
}
