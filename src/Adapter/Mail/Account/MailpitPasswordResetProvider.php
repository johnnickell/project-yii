<?php

declare(strict_types=1);

namespace App\Adapter\Mail\Account;

use App\Adapter\Account\AccountOrigin;
use App\Adapter\Persistence\Account\AccountSql;
use App\Adapter\Persistence\Account\Repository\PendingAccountUsers;
use Closure;
use Fight\AccessControl\Application\AccessControl\CredentialDelivery\Service\CredentialDeliveryInvocation;
use Fight\AccessControl\Application\AccessControl\CredentialDelivery\Service\CredentialDeliveryOutcome;
use Fight\AccessControl\Application\AccessControl\CredentialDelivery\Service\CredentialDeliveryProvider;
use Fight\AccessControl\Application\AccessControl\Timing\Service\Clock;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDeliveryClaimToken;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\CredentialDeliveryStatus;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetCredential;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetDeliveryId;
use Fight\AccessControl\Domain\AccessControl\PasswordResetGrant\PasswordResetGrantRepository;
use LogicException;
use SensitiveParameter;
use Symfony\Component\Mailer\MailerInterface;
use Symfony\Component\Mime\Email;

/**
 * Class MailpitPasswordResetProvider
 *
 * Captures only current, claimed reset delivery at the configured local origin.
 */
final readonly class MailpitPasswordResetProvider implements CredentialDeliveryProvider
{
    private string $origin;

    /**
     * Constructs MailpitPasswordResetProvider
     *
     * @phpstan-param Closure(): ?CredentialDeliveryClaimToken $takeWrittenClaim
     */
    public function __construct(
        private MailerInterface $mailer,
        private AccountSql $sql,
        private PasswordResetGrantRepository $grants,
        private Clock $clock,
        string|false $origin,
        private Closure $takeWrittenClaim
    ) {
        if (!AccountOrigin::isValid($origin)) {
            throw new LogicException('Set the verified local HTTPS origin before reset delivery.');
        }

        $this->origin = $origin;
    }

    /** @inheritDoc */
    public function deliver(#[SensitiveParameter] CredentialDeliveryInvocation $invocation): CredentialDeliveryOutcome
    {
        $claim = ($this->takeWrittenClaim)();
        if (
            $claim === null || $invocation->getPurpose() !== 'password_reset'
            || $invocation->getActivationOrigin() !== null
        ) {
            return CredentialDeliveryOutcome::PERMANENT_FAILURE;
        }

        // Serialize the final authorization read, not the SMTP call.
        $mail = $this->sql->withWriterLock(function () use ($invocation, $claim): ?Email {
            $id = PasswordResetDeliveryId::fromString($invocation->getIdempotencyId());
            $grant = $this->grants->getByDeliveryId($id);
            $at = $this->clock->now();
            $delivery = $grant?->getDelivery();
            $recipient = $invocation->getEmail()->canonical();
            $credential = PasswordResetCredential::fromString($invocation->getCredential());
            if (
                $grant === null || $delivery === null || !$grant->isUsableAt($at)
                || $this->grants->getLatestByUserId($grant->getUserId())?->getId()->equals($grant->getId()) !== true
                || $delivery->getStatus() !== CredentialDeliveryStatus::CLAIMED
                || $delivery->getClaimToken()?->equals($claim) !== true
                || $delivery->getLeaseUntil() <= $at || $delivery->getEmail()->canonical() !== $recipient
                || !$grant->matchesCredential($credential)
            ) {
                return null;
            }

            $user = new PendingAccountUsers($this->sql)->getById($grant->getUserId());
            if ($user === null || !$grant->isAuthorizedBy($user) || $user->getEmail()->canonical() !== $recipient) {
                return null;
            }

            $link = $this->origin.'/reset-password/complete#'.http_build_query([
                'user_id' => $grant->getUserId()->toString(), 'credential' => $credential->toString()
            ], '', '&', PHP_QUERY_RFC3986);
            $body = "Open this link to choose a new password:\n".$link;
            $mail = new Email()->from('account@example.test')->to($recipient)
                ->subject('Reset your password')->text($body);
            $mail->getHeaders()->addIdHeader('Message-ID', $invocation->getIdempotencyId().'@example.test');

            return $mail;
        });
        if ($mail === null) {
            return CredentialDeliveryOutcome::PERMANENT_FAILURE;
        }

        $this->mailer->send($mail);

        return CredentialDeliveryOutcome::DELIVERED;
    }
}
