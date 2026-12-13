<?php

declare(strict_types=1);

namespace App\Adapter\Persistence\Account\Repository;

use App\Adapter\Persistence\Account\AccountSql;
use App\Adapter\Persistence\Account\StoredRefreshSession;
use DateTimeImmutable;
use DateTimeZone;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshCredential;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSession;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionId;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionRepository;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Domain\Repository\Pagination;
use Fight\Common\Domain\Repository\ResultSet;
use LogicException;

/**
 * Class SqlRefreshSessionRepository
 *
 * Session authority and digest history share the account writer fence and audit connection.
 */
final readonly class SqlRefreshSessionRepository implements RefreshSessionRepository
{
    /**
     * Constructs SqlRefreshSessionRepository
     */
    public function __construct(private AccountSql $sql)
    {
    }

    /** @inheritDoc */
    public function getById(RefreshSessionId $id): ?RefreshSession
    {
        return $this->find('s.id = :value', $id->toString());
    }

    /** @inheritDoc */
    public function getByCredential(RefreshCredential $refreshCredential): ?RefreshSession
    {
        return $this->byDigest($refreshCredential, true);
    }

    /** @inheritDoc */
    public function getByUsedCredential(RefreshCredential $refreshCredential): ?RefreshSession
    {
        return $this->byDigest($refreshCredential, false);
    }

    /** @inheritDoc */
    public function getByUserId(UserId $userId, DateTimeImmutable $at, Pagination $pagination): ResultSet
    {
        throw new LogicException('Session listing is not configured.');
    }

    /** @inheritDoc */
    public function getAllActiveByUserId(UserId $userId, DateTimeImmutable $at): array
    {
        $this->sql->fence();
        $instant = $this->time($at);

        return $this->sessions(
            's.user_id = :user AND NOT s.revoked AND s.idle_expires_at > :idle AND s.absolute_expires_at > :absolute',
            ['user' => $userId->toString(), 'idle' => $instant, 'absolute' => $instant]
        );
    }

    /**
     * Inserts the first session inside its owning User update transaction
     */
    public function add(RefreshSession $session): void
    {
        $this->sql->fence();
        if ($session->getRevision() !== 0 || $session->isRevoked()) {
            throw new LogicException('Expected a new refresh session.');
        }

        $this->sql->insert('account_refresh_session', [
            'id'                     => $session->getId()->toString(),
            'user_id'                => $session->getUserId()->toString(),
            'authentication_version' => $session->getAuthenticationVersion(),
            'remembered'             => $session->isRemembered(),
            'created_at'             => $this->time($session->getCreatedAt()),
            'absolute_expires_at'    => $this->time($session->getAbsoluteExpiresAt()),
            ...$this->activity($session)
        ]);
        $this->addDigest($session);
    }

    /** @inheritDoc */
    public function replace(RefreshSession $expected, RefreshSession $replacement): bool
    {
        $this->sql->fence();
        $current = $this->getById($expected->getId());
        if (
            $current === null || $current->isRevoked() || $this->identity($current) !== $this->identity($expected)
            || $this->activity($current) !== $this->activity($expected)
            || $current->getCredentialDigest() !== $expected->getCredentialDigest()
            || $this->identity($current) !== $this->identity($replacement)
            || $replacement->getRevision() !== $current->getRevision() + 1
        ) {
            return false;
        }

        $sameDigest = $replacement->getCredentialDigest() === $current->getCredentialDigest();
        if ($replacement->isRevoked()) {
            if (!$sameDigest || $this->activity($current->revoke()) !== $this->activity($replacement)) {
                return false;
            }
        } else {
            if (
                $sameDigest || $replacement->getLastActivityAt() < $current->getLastActivityAt()
                || !$current->isUsableAt($replacement->getLastActivityAt())
            ) {
                return false;
            }

            $this->addDigest($replacement);
        }

        $this->sql->update('account_refresh_session', $current->getId()->toString(), $this->activity($replacement));

        return true;
    }

    /**
     * Finds a digest in its authoritative current or used generation
     */
    private function byDigest(RefreshCredential $credential, bool $current): ?RefreshSession
    {
        $operator = $current ? '=' : '<';

        return $this->find(
            "EXISTS (SELECT 1 FROM account_refresh_credential m WHERE m.session_id = s.id AND m.digest = :value
                AND m.generation $operator s.revision - CAST(s.revoked AS integer))",
            $credential->digest()
        );
    }

    /**
     * Reads authority and history together so rotation cannot split their snapshots
     */
    private function find(string $predicate, string $value): ?RefreshSession
    {
        return $this->sessions($predicate, ['value' => $value])[0] ?? null;
    }

    /**
     * Reads session authority and its ordered digest history in one query
     *
     * @phpstan-param array<string, string> $parameters
     * @return list<RefreshSession>
     */
    private function sessions(string $predicate, array $parameters): array
    {
        $rows = $this->sql->all(
            <<<SQL
            SELECT s.*, (SELECT json_agg(c.digest ORDER BY c.generation) FROM account_refresh_credential c
                WHERE c.session_id = s.id) AS digests
            FROM account_refresh_session s WHERE $predicate ORDER BY s.id
            SQL,
            $parameters
        );

        return array_map(StoredRefreshSession::restore(...), $rows);
    }

    /**
     * Stores only a one-way digest, never the presented credential
     */
    private function addDigest(RefreshSession $session): void
    {
        $this->sql->insert('account_refresh_credential', [
            'digest'     => $session->getCredentialDigest(),
            'session_id' => $session->getId()->toString(),
            'generation' => $session->getRevision()
        ]);
    }

    /**
     * Returns the immutable attributes that bind a session family
     *
     * @return list<scalar>
     */
    private function identity(RefreshSession $session): array
    {
        return [
            $session->getId()->toString(),
            $session->getUserId()->toString(),
            $session->getAuthenticationVersion(),
            $session->isRemembered(),
            $this->time($session->getCreatedAt()),
            $this->time($session->getAbsoluteExpiresAt())
        ];
    }

    /**
     * Returns the mutable session record, excluding the separately stored digest
     *
     * @return array<string, scalar>
     */
    private function activity(RefreshSession $session): array
    {
        return [
            'activity_at'     => $this->time($session->getLastActivityAt()),
            'idle_expires_at' => $this->time($session->getIdleExpiresAt()),
            'revoked'         => $session->isRevoked(),
            'revision'        => $session->getRevision()
        ];
    }

    /**
     * Serializes instants without losing equality within one second
     */
    private function time(DateTimeImmutable $at): string
    {
        return $at->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.uP');
    }
}
