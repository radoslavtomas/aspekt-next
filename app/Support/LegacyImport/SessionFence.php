<?php

namespace App\Support\LegacyImport;

use Illuminate\Database\Connection;
use PDO;
use WeakReference;

final class SessionFence
{
    /** @var WeakReference<PDO> */
    private readonly WeakReference $pdo;

    private bool $failed = false;

    private ?int $sessionId = null;

    public function __construct(private readonly Connection $connection)
    {
        // Laravel retries a lost query or BEGIN by default, losing session locks and snapshots.
        // Install this BEFORE opening/verifying the first physical session. Never restore it.
        $connection->setReconnector(function (): never {
            $this->failed = true;
            throw new ImportFailure('connection_session_lost');
        });
        $this->pdo = WeakReference::create($connection->getPdo());
        // Do not keep a strong PDO reference: disconnect must actually close/release its locks.
        $connection->beforeExecuting(function (): void {
            $this->assertCurrent();
        });
        $connection->beforeStartingTransaction(function (): void {
            $this->assertCurrent();
        });
    }

    public function assertCurrent(): void
    {
        $pdo = $this->pdo->get();
        if ($this->failed || $pdo === null || $this->connection->getRawPdo() !== $pdo
            || ! in_array($this->connection->getRawReadPdo(), [null, $pdo], true)
            || ! in_array($this->connection->getRawDirectPdo(), [null, $pdo], true)) {
            $this->failed = true;
            throw new ImportFailure('connection_session_lost');
        }
    }

    public function assertLive(): void
    {
        $this->assertCurrent();
        if ($this->connection->getDriverName() === 'sqlite') {
            return;
        }
        try {
            // PDO, not a reconnect-capable abstraction. Metadata only, no values or bindings.
            $row = $this->pdo->get()->query('SELECT CONNECTION_ID() AS id, @@session.time_zone AS zone, @@session.sql_mode AS sql_mode')->fetch(PDO::FETCH_ASSOC);
            $id = Canonical::integer($row['id'] ?? null);
            if ($this->sessionId !== null && $this->sessionId !== $id) {
                throw new ImportFailure('connection_session_lost');
            }
            $this->sessionId = $id;
            if (($row['zone'] ?? null) !== '+00:00') {
                throw new ImportFailure('sql_session_timezone_drift');
            }
            ConnectionGuard::requireStrictMode($row['sql_mode'] ?? null);
        } catch (\Throwable $failure) {
            $this->failed = true;
            if ($failure instanceof ImportFailure) {
                throw $failure;
            }
            throw new ImportFailure('connection_session_lost');
        }
    }
}
