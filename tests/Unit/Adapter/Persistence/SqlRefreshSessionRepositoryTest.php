<?php

declare(strict_types=1);

namespace App\Tests\Unit\Adapter\Persistence;

use App\Adapter\Persistence\Account\AccountSql;
use App\Adapter\Persistence\Account\Repository\SqlRefreshSessionRepository;
use App\Adapter\Persistence\Account\StoredRefreshSession;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshCredential;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSession;
use Fight\AccessControl\Domain\AccessControl\RefreshSession\RefreshSessionId;
use Fight\AccessControl\Domain\AccessControl\User\UserId;
use Fight\Common\Domain\Repository\Pagination;
use LogicException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use UnexpectedValueException;
use Yiisoft\Db\Driver\Pdo\PdoCommandInterface;

/**
 * Class SqlRefreshSessionRepositoryTest
 */
#[CoversClass(SqlRefreshSessionRepository::class)]
#[CoversClass(StoredRefreshSession::class)]
final class SqlRefreshSessionRepositoryTest extends AccountDatabaseTestCase
{
    /**
     * Writes ordered digests, refuses a stale writer and keeps history when revoking
     */
    public function testRotationAndRevocationKeepOneFamily(): void
    {
        [$db, $command] = $this->database();
        $row = [];
        $digests = [];
        $command->method('insert')->willReturnCallback(
            function (string $table, array $record) use (&$row, &$digests, $command): PdoCommandInterface {
                if ($table === 'account_refresh_session') {
                    $row = $record;
                } else {
                    self::assertSame('account_refresh_credential', $table);
                    self::assertSame($row['id'], $record['session_id']);
                    self::assertSame(count($digests), $record['generation']);
                    $digests[] = $record['digest'];
                }

                return $command;
            }
        );
        $command->method('update')->willReturnCallback(
            function (string $table, array $record, array $condition) use (&$row, $command): PdoCommandInterface {
                self::assertSame('account_refresh_session', $table);
                self::assertSame(['id' => $row['id']], $condition);
                $row = [...$row, ...$record];

                return $command;
            }
        );
        $command->method('queryAll')->willReturnCallback(
            static function () use (&$row, &$digests): array {
                return $row === [] ? [] : [[...$row, 'digests' => json_encode($digests, JSON_THROW_ON_ERROR)]];
            }
        );

        $sessions = new SqlRefreshSessionRepository(new AccountSql($db));
        $first = RefreshCredential::fromString(str_repeat('a', 64));
        $second = RefreshCredential::fromString(str_repeat('b', 64));
        $original = $this->startSession($first);
        self::assertNull($sessions->getById($original->getId()));
        $sessions->add($original);
        self::assertTrue($sessions->getByCredential($first)?->matchesCredential($first));
        $active = $sessions->getAllActiveByUserId($original->getUserId(), self::time());
        self::assertCount(1, $active);
        self::assertTrue($active[0]->matchesCredential($first));

        $rotatedAt = self::time()->modify('+1 second');
        $rotated = $original->rotate($second, $rotatedAt, $rotatedAt->modify('+1 day'));
        self::assertTrue($sessions->replace($original, $rotated));
        self::assertFalse($sessions->replace($original, $rotated));
        $reloaded = $sessions->getByUsedCredential($first);
        self::assertNotNull($reloaded);
        self::assertTrue($reloaded->matchesUsedCredential($first));
        self::assertTrue($reloaded->matchesCredential($second));
        self::assertEquals($original->getAbsoluteExpiresAt(), $reloaded->getAbsoluteExpiresAt());

        $third = RefreshCredential::fromString(str_repeat('c', 64));
        $other = $original->rotate($third, self::time(), self::time()->modify('+1 day'));
        $fourth = RefreshCredential::fromString(str_repeat('d', 64));
        $backdated = $other->rotate($fourth, self::time(), self::time()->modify('+1 day'));
        self::assertFalse($sessions->replace($rotated, $backdated));
        self::assertFalse($sessions->replace($rotated, $other->revoke()));
        self::assertTrue($sessions->replace($rotated, $rotated->revoke()));
        self::assertTrue($sessions->getById($original->getId())?->isRevoked());
        self::assertSame([$first->digest(), $second->digest()], $digests);
        self::assertFalse($sessions->replace($rotated, $rotated->revoke()));
    }

    /**
     * Refuses operations not owned by the current-session slice
     */
    #[DataProvider('unsupported')]
    public function testUnsupportedOperationsCannotWrite(string $operation): void
    {
        [$db, $command] = $this->database();
        $command->expects(self::never())->method('insert');
        $command->expects(self::never())->method('update');
        $sessions = new SqlRefreshSessionRepository(new AccountSql($db));
        $session = $this->startSession(RefreshCredential::fromString(str_repeat('a', 64)));
        $this->expectException(LogicException::class);

        match ($operation) {
            'list' => $sessions->getByUserId($session->getUserId(), self::time(), new Pagination()),
            default => $sessions->add($session->revoke())
        };
    }

    /** @return iterable<string, array{string}> */
    public static function unsupported(): iterable
    {
        yield 'list page' => ['list'];
        yield 'insert a revoked session' => ['revoked'];
    }

    /**
     * A corrupt history is an operational error, not a missing session
     */
    #[DataProvider('corruptHistories')]
    public function testCorruptHistoryIsNotAnonymous(string $history, int $revision): void
    {
        $this->expectException(UnexpectedValueException::class);
        StoredRefreshSession::restore([
            'activity_at' => '2026-01-01T10:10:10+00:00',
            'digests'     => $history,
            'revoked'     => false,
            'revision'    => $revision
        ]);
    }

    /** @return iterable<string, array{string, int}> */
    public static function corruptHistories(): iterable
    {
        yield 'missing generation' => ['[]', 1];
        yield 'invalid digest' => ['[null]', 0];
    }

    /**
     * Forms an ordinary refresh session with separate idle and absolute boundaries
     */
    private function startSession(RefreshCredential $credential): RefreshSession
    {
        $at = self::time();

        return RefreshSession::start(
            RefreshSessionId::generate(),
            UserId::generate(),
            $credential,
            $at,
            $at->modify('+1 day'),
            $at->modify('+2 days'),
            1,
            false
        );
    }
}
