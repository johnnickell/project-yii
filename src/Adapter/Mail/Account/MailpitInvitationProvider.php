<?php

declare(strict_types=1);

namespace App\Adapter\Mail\Account;

use App\Adapter\Account\AccountOrigin;
use Fight\AccessControl\Application\AccessControl\CredentialDelivery\Service\CredentialDeliveryInvocation;
use Fight\AccessControl\Application\AccessControl\CredentialDelivery\Service\CredentialDeliveryOutcome;
use Fight\AccessControl\Application\AccessControl\CredentialDelivery\Service\CredentialDeliveryProvider;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationCredential;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationDeliveryId;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationGrantRepository;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationOrigin;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDeliveryStatus;
use LogicException;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;

/**
 * Class MailpitInvitationProvider
 *
 * Local capture only. The message ID stays stable across a lost provider acknowledgment.
 */
final readonly class MailpitInvitationProvider implements CredentialDeliveryProvider
{
    private string $origin;

    /**
     * Constructs MailpitInvitationProvider
     */
    public function __construct(
        private MailerInterface $mailer,
        private ActivationGrantRepository $activationGrantRepository,
        string|false $origin
    ) {
        if (!AccountOrigin::isValid($origin)) {
            throw new LogicException('Set YII_ACCOUNT_ORIGIN to the verified HTTPS origin before invitation delivery.');
        }

        $this->origin = $origin;
    }

    /** @inheritDoc */
    public function deliver(CredentialDeliveryInvocation $invocation): CredentialDeliveryOutcome
    {
        if ($invocation->getActivationOrigin() !== ActivationOrigin::PRIVATE_INVITATION) {
            return CredentialDeliveryOutcome::PERMANENT_FAILURE;
        }

        $deliveryId = ActivationDeliveryId::fromString($invocation->getIdempotencyId());
        $grant = $this->activationGrantRepository->getByDeliveryId($deliveryId);
        $credential = ActivationCredential::fromString($invocation->getCredential());
        $recipient = $invocation->getEmail()->canonical();
        if (
            $grant === null || !$grant->isIssued() || $grant->getOrigin() !== ActivationOrigin::PRIVATE_INVITATION
            || !$grant->ownsDelivery($deliveryId, $grant->getUserId())
            || $grant->getDelivery()->getStatus() !== CredentialDeliveryStatus::CLAIMED
            || $grant->getDelivery()->getEmail()->canonical() !== $recipient || !$grant->matchesCredential($credential)
        ) {
            return CredentialDeliveryOutcome::PERMANENT_FAILURE;
        }

        $link = $this->origin.'/activate#'.http_build_query([
            'user_id'    => $grant->getUserId()->toString(),
            'credential' => $credential->toString()
        ], '', '&', PHP_QUERY_RFC3986);
        $body = "You have a pending administrator invitation.\n\nOpen this link to choose a password:\n".$link;
        $mail = new Email()->from('account@example.test')->to($recipient)
            ->subject('Your administrator invitation')->text($body);
        $mail->getHeaders()->addIdHeader('Message-ID', $invocation->getIdempotencyId().'@example.test');
        $this->mailer->send($mail);

        return CredentialDeliveryOutcome::DELIVERED;
    }
}
