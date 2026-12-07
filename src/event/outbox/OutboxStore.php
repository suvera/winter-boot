<?php
declare(strict_types=1);

namespace dev\winterframework\event\outbox;

use dev\winterframework\core\System;
use dev\winterframework\event\EventsConfig;
use dev\winterframework\exception\code\EventError;
use dev\winterframework\exception\WinterException;
use dev\winterframework\pdbc\DataSource;
use dev\winterframework\pdbc\pdo\PdoConnection;
use dev\winterframework\pdbc\support\IsolatedConnectionProvider;
use PDO;
use Throwable;

/**
 * The outbox table (2.4+). Rows are INSERTed on the DataSource's current
 * connection, so they commit or roll back with the caller's transaction.
 * The relay's statements run on an isolated connection and commit at once.
 *
 * Claims are portable (no SKIP LOCKED): a conditional UPDATE takes a row
 * whose claim has expired, and only the holder of that claim token may
 * complete or reschedule it. Portable SQL for PostgreSQL, MySQL/MariaDB
 * and SQLite.
 */
class OutboxStore {

    public const PENDING = 'PENDING';
    public const COMPLETED = 'COMPLETED';
    public const FAILED = 'FAILED';

    public function __construct(
        private readonly DataSource $dataSource,
        private readonly EventsConfig $config,
    ) {
        if (!$dataSource instanceof IsolatedConnectionProvider) {
            throw new WinterException('The outbox needs a DataSource implementing ' . IsolatedConnectionProvider::class
                . ' (PdoDataSource does)')->withWinterErrorCode(EventError::CONFIG_INVALID);
        }
    }

    /** The table's DDL; $driver is a PDO driver name (pgsql, mysql, sqlite). */
    public function getCreateTableSql(string $driver = 'pgsql'): array {
        $t = $this->config->table;
        $text = $driver === 'mysql' ? 'MEDIUMTEXT' : 'TEXT';
        $suffix = $driver === 'mysql' ? ' ENGINE=InnoDB DEFAULT CHARSET=utf8mb4' : '';
        $idx = $driver === 'mysql' ? 'CREATE INDEX ' : 'CREATE INDEX IF NOT EXISTS ';
        $base = str_replace('.', '_', $t);
        return [
            'CREATE TABLE IF NOT EXISTS ' . $t . ' ('
            . 'id VARCHAR(36) NOT NULL PRIMARY KEY, '
            . 'event_id VARCHAR(36) NOT NULL, '
            . 'listener_id VARCHAR(255) NOT NULL, '
            . 'event_type VARCHAR(255) NOT NULL, '
            . 'payload ' . $text . ' NOT NULL, '
            . 'status VARCHAR(16) NOT NULL, '
            . 'attempts INTEGER NOT NULL DEFAULT 0, '
            . 'last_error VARCHAR(255) NULL, '
            . 'published_at BIGINT NOT NULL, '
            . 'next_attempt_at BIGINT NOT NULL, '
            . 'claimed_by VARCHAR(64) NULL, '
            . 'claim_until BIGINT NOT NULL DEFAULT 0, '
            . 'completed_at BIGINT NULL)' . $suffix,
            $idx . $base . '_due ON ' . $t . ' (status, next_attempt_at)',
            $idx . $base . '_done ON ' . $t . ' (status, completed_at)',
        ];
    }

    /**
     * Writes rows on the current connection (the caller's transaction).
     * @param array<int, array{listenerId: string}> $listeners
     * @return bool whether that connection was inside a transaction
     * @throws WinterException WINTER-EVENT-0006 / 0007
     */
    public function insert(string $eventId, string $eventType, string $payload, array $listeners): bool {
        $conn = $this->dataSource->getConnection();
        if (!$conn instanceof PdoConnection) {
            throw new WinterException('The outbox needs PDO connections')->withWinterErrorCode(EventError::CONFIG_INVALID);
        }
        $pdo = $conn->getPdo();
        $inTxn = $pdo->inTransaction();
        if (!$inTxn && $this->config->requireTransaction) {
            throw new WinterException('publish() with durable listeners outside a transaction on the outbox DataSource'
                . ' (winter.events.outbox.requireTransaction)')->withWinterErrorCode(EventError::NO_TRANSACTION);
        }
        $now = System::currentTimeMillis();
        $this->withExceptions($pdo, function (PDO $pdo) use ($eventId, $eventType, $payload, $listeners, $now): void {
            $st = $pdo->prepare('INSERT INTO ' . $this->config->table . ' (id, event_id, listener_id, event_type, payload,'
                . ' status, attempts, published_at, next_attempt_at, claim_until) VALUES (?, ?, ?, ?, ?, ?, 0, ?, ?, 0)');
            foreach ($listeners as $l) {
                $st->execute([self::uuid(), $eventId, $l['listenerId'], $eventType, $payload, self::PENDING, $now, $now]);
            }
        }, 'insert');
        return $inTxn;
    }

    /**
     * Claims up to $limit due rows for the given listener ids.
     * @param string[] $listenerIds
     * @return array<int, array<string, mixed>> claimed rows (attempts already incremented)
     */
    public function claim(array $listenerIds, int $limit, string $token, ?int $now = null): array {
        if ($listenerIds === []) {
            return [];
        }
        $now ??= System::currentTimeMillis();
        return $this->isolated(function (PDO $pdo) use ($listenerIds, $limit, $token, $now): array {
            $in = implode(', ', array_fill(0, count($listenerIds), '?'));
            $st = $pdo->prepare('SELECT id FROM ' . $this->config->table . ' WHERE status = ? AND next_attempt_at <= ?'
                . ' AND claim_until < ? AND listener_id IN (' . $in . ') ORDER BY next_attempt_at, published_at LIMIT '
                . max(1, $limit));
            $st->execute(array_merge([self::PENDING, $now, $now], $listenerIds));
            $ids = $st->fetchAll(PDO::FETCH_COLUMN);
            if ($ids === []) {
                return [];
            }
            $upd = $pdo->prepare('UPDATE ' . $this->config->table . ' SET claimed_by = ?, claim_until = ?,'
                . ' attempts = attempts + 1 WHERE id = ? AND status = ? AND claim_until < ?');
            $claimed = [];
            foreach ($ids as $id) {
                $upd->execute([$token, $now + $this->config->claimTtlMs, $id, self::PENDING, $now]);
                if ($upd->rowCount() === 1) {
                    $claimed[] = $id;
                }
            }
            if ($claimed === []) {
                return [];
            }
            $sel = $pdo->prepare('SELECT id, event_id, listener_id, event_type, payload, attempts, published_at FROM '
                . $this->config->table . ' WHERE claimed_by = ? AND id IN ('
                . implode(', ', array_fill(0, count($claimed), '?')) . ')');
            $sel->execute(array_merge([$token], $claimed));
            return $sel->fetchAll(PDO::FETCH_ASSOC);
        });
    }

    /** @return bool false when the claim was lost (another relay took the row after it expired) */
    public function complete(string $id, string $token): bool {
        $now = System::currentTimeMillis();
        return $this->isolated(function (PDO $pdo) use ($id, $token, $now): bool {
            if ($this->config->retentionCompletedMs === 0) {
                $st = $pdo->prepare('DELETE FROM ' . $this->config->table . ' WHERE id = ? AND claimed_by = ?');
                $st->execute([$id, $token]);
            } else {
                $st = $pdo->prepare('UPDATE ' . $this->config->table . ' SET status = ?, completed_at = ?, claimed_by = NULL,'
                    . ' claim_until = 0, last_error = NULL WHERE id = ? AND claimed_by = ?');
                $st->execute([self::COMPLETED, $now, $id, $token]);
            }
            return $st->rowCount() === 1;
        });
    }

    /**
     * Records a failed delivery: retried after backoff, or FAILED for good
     * when $permanent or the attempts are used up. Stores the exception
     * class only.
     */
    public function fail(string $id, string $token, int $attempts, string $errorClass, bool $permanent = false): bool {
        $now = System::currentTimeMillis();
        $final = $permanent || $attempts >= $this->config->maxAttempts;
        return $this->isolated(function (PDO $pdo) use ($id, $token, $attempts, $errorClass, $final, $now): bool {
            $st = $pdo->prepare('UPDATE ' . $this->config->table . ' SET status = ?, next_attempt_at = ?, claimed_by = NULL,'
                . ' claim_until = 0, last_error = ? WHERE id = ? AND claimed_by = ?');
            $st->execute([$final ? self::FAILED : self::PENDING, $now + $this->config->backoffMs($attempts),
                substr($errorClass, 0, 255), $id, $token]);
            return $st->rowCount() === 1;
        });
    }

    /** Deletes COMPLETED rows older than the retention; returns how many. */
    public function cleanup(?int $now = null): int {
        if ($this->config->retentionCompletedMs === 0) {
            return 0;
        }
        $cutoff = ($now ?? System::currentTimeMillis()) - $this->config->retentionCompletedMs;
        return $this->isolated(function (PDO $pdo) use ($cutoff): int {
            $st = $pdo->prepare('DELETE FROM ' . $this->config->table . ' WHERE status = ? AND completed_at < ?');
            $st->execute([self::COMPLETED, $cutoff]);
            return $st->rowCount();
        });
    }

    public static function uuid(): string {
        $b = random_bytes(16);
        $b[6] = chr((ord($b[6]) & 0x0f) | 0x40);
        $b[8] = chr((ord($b[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($b), 4));
    }

    private function isolated(callable $fn): mixed {
        /** @var IsolatedConnectionProvider&DataSource $ds */
        $ds = $this->dataSource;
        $conn = $ds->beginIsolation();
        try {
            if (!$conn instanceof PdoConnection) {
                throw new WinterException('The outbox needs PDO connections')->withWinterErrorCode(EventError::CONFIG_INVALID);
            }
            $pdo = $conn->getPdo();
            // Commit explicitly, whatever the connection's autocommit setting.
            return $this->withExceptions($pdo, function (PDO $pdo) use ($fn): mixed {
                $pdo->beginTransaction();
                try {
                    $out = $fn($pdo);
                    $pdo->commit();
                    return $out;
                } catch (Throwable $e) {
                    if ($pdo->inTransaction()) {
                        $pdo->rollBack();
                    }
                    throw $e;
                }
            }, 'relay');
        } finally {
            $ds->endIsolation();
        }
    }

    private function withExceptions(PDO $pdo, callable $fn, string $what): mixed {
        $errMode = $pdo->getAttribute(PDO::ATTR_ERRMODE);
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        try {
            return $fn($pdo);
        } catch (WinterException $e) {
            throw $e;
        } catch (Throwable $e) {
            // The driver message may quote values: keep it as the cause only.
            throw new WinterException('Outbox ' . $what . ' failed on table ' . $this->config->table, 0, $e)
                ->withWinterErrorCode(EventError::OUTBOX_WRITE_FAILED);
        } finally {
            $pdo->setAttribute(PDO::ATTR_ERRMODE, $errMode);
        }
    }
}
