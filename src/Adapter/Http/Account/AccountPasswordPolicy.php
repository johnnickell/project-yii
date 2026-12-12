<?php

declare(strict_types=1);

namespace App\Adapter\Http\Account;

use LogicException;
use SensitiveParameter;

/**
 * Class AccountPasswordPolicy
 */
final readonly class AccountPasswordPolicy
{
    public const string GUIDANCE = self::COMPOSITION.' Known-common passwords cannot be used.';

    private const string COMPOSITION = 'Use 8–128 characters: uppercase, lowercase, number and symbol.';

    private string $corpus;

    /**
     * Constructs AccountPasswordPolicy
     */
    public function __construct(string|false $corpus, string $checksum)
    {
        if ($corpus === false || !hash_equals($checksum, hash('sha256', $corpus))) {
            throw new LogicException('The account password corpus is missing or invalid.');
        }

        $this->corpus = $corpus;
    }

    /**
     * Checks composition and the pinned common-password digest list without changing password bytes
     */
    public function accepts(#[SensitiveParameter] string $password): bool
    {
        // Verify the lazily loaded corpus before returning password guidance.
        $length = strlen($this->corpus);
        if (
            preg_match('/\p{Lu}/u', $password) !== 1 || preg_match('/\p{Ll}/u', $password) !== 1
            || preg_match('/\p{N}/u', $password) !== 1 || preg_match('/[\p{P}\p{S}]/u', $password) !== 1
        ) {
            return false;
        }

        // Normalize only the lookup and scan the pinned fixed-width digest lines without early exit.
        $digest = hash('sha256', strtolower($password));
        $match = 0;
        for ($offset = 0; $offset < $length; $offset += 65) {
            $match |= (int) hash_equals($digest, substr($this->corpus, $offset, 64));
        }

        return $match === 0;
    }
}
