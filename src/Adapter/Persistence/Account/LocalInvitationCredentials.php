<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Account;

use Closure;
use Fight\AccessControl\Application\AccessControl\ActivationGrant\Service\ActivationCredentialGenerator;
use Fight\AccessControl\Application\AccessControl\ActivationGrant\Service\InvitationDeliveryCipher;
use Fight\AccessControl\Application\AccessControl\PasswordResetGrant\Service\PasswordResetDeliveryCipher;
use Fight\AccessControl\Domain\AccessControl\ActivationGrant\ActivationCredential;
use Fight\AccessControl\Domain\AccessControl\CredentialDelivery\EncryptedCredentialMaterial;
use LogicException;
use SensitiveParameter;

/**
 * Class LocalInvitationCredentials
 *
 * Protects resumption material with a key kept outside the database and source control.
 */
final readonly class LocalInvitationCredentials implements
    ActivationCredentialGenerator,
    InvitationDeliveryCipher,
    PasswordResetDeliveryCipher
{
    /**
     * Constructs LocalInvitationCredentials
     *
     * @param Closure(): (string|false) $readKey
     */
    public function __construct(private Closure $readKey)
    {
    }

    /** @inheritDoc */
    public function generate(): ActivationCredential
    {
        return ActivationCredential::fromString(bin2hex(random_bytes(32)));
    }

    /** @inheritDoc */
    public function encrypt(#[SensitiveParameter] string $plaintext): string
    {
        $nonce = random_bytes(SODIUM_CRYPTO_SECRETBOX_NONCEBYTES);

        return bin2hex($nonce.sodium_crypto_secretbox($plaintext, $nonce, $this->key()));
    }

    /** @inheritDoc */
    public function decrypt(EncryptedCredentialMaterial $encryptedMaterial): string
    {
        $encoded = $encryptedMaterial->reveal();
        if (!ctype_xdigit($encoded) || strlen($encoded) % 2 !== 0) {
            throw new LogicException('Invalid invitation delivery material.');
        }

        $packed = hex2bin($encoded);
        $overhead = SODIUM_CRYPTO_SECRETBOX_NONCEBYTES + SODIUM_CRYPTO_SECRETBOX_MACBYTES;
        if ($packed === false || strlen($packed) <= $overhead) {
            throw new LogicException('Invalid invitation delivery material.');
        }

        $opening = sodium_crypto_secretbox_open(
            substr($packed, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            substr($packed, 0, SODIUM_CRYPTO_SECRETBOX_NONCEBYTES),
            $this->key()
        );

        return $opening === false ? throw new LogicException('Could not open invitation delivery material.') : $opening;
    }

    /**
     * Checks that delivery is configured before considering recovery eligibility
     */
    public function requireKey(): void
    {
        $this->key();
    }

    /**
     * Requires the private, checkout-local key without exposing it in diagnostics
     */
    private function key(): string
    {
        $source = ($this->readKey)();
        $encoded = $source === false ? '' : rtrim($source, "\n");
        if (strlen($encoded) !== 2 * SODIUM_CRYPTO_SECRETBOX_KEYBYTES || !ctype_xdigit($encoded)) {
            throw new LogicException('Prepare the private invitation delivery key.');
        }

        $key = hex2bin($encoded);
        assert(is_string($key));

        return $key;
    }
}
