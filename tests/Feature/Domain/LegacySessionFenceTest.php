<?php

namespace Tests\Feature\Domain;

use App\Support\LegacyImport\ImportFailure;
use App\Support\LegacyImport\SessionFence;
use Illuminate\Database\Connection;
use Tests\TestCase;

class LegacySessionFenceTest extends TestCase
{
    public function test_missing_session_never_invokes_laravel_reconnect_or_retries_a_query(): void
    {
        $connection = new Connection(new \PDO('sqlite::memory:'), ':memory:', '', ['driver' => 'sqlite']);
        new SessionFence($connection);
        $connection->disconnect();
        $this->expectException(ImportFailure::class);
        $connection->selectOne('SELECT 1');
    }

    public function test_explicit_reconnect_is_not_a_silent_lock_or_snapshot_reacquisition(): void
    {
        $connection = new Connection(new \PDO('sqlite::memory:'), ':memory:', '', ['driver' => 'sqlite']);
        new SessionFence($connection);
        $this->expectException(ImportFailure::class);
        $connection->reconnect();
    }

    public function test_physical_pdo_replacement_is_rejected_before_a_query(): void
    {
        $connection = new Connection(new \PDO('sqlite::memory:'), ':memory:', '', ['driver' => 'sqlite']);
        new SessionFence($connection);
        $connection->setPdo(new \PDO('sqlite::memory:'));
        $this->expectException(ImportFailure::class);
        $connection->selectOne('SELECT 1');
    }

    public function test_physical_pdo_replacement_is_rejected_before_begin(): void
    {
        $connection = new Connection(new \PDO('sqlite::memory:'), ':memory:', '', ['driver' => 'sqlite']);
        new SessionFence($connection);
        $connection->setPdo(new \PDO('sqlite::memory:'));
        $this->expectException(ImportFailure::class);
        $connection->beginTransaction();
    }

    public function test_read_session_substitution_is_not_an_implicit_read_write_split(): void
    {
        $connection = new Connection(new \PDO('sqlite::memory:'), ':memory:', '', ['driver' => 'sqlite']);
        new SessionFence($connection);
        $connection->setReadPdo(new \PDO('sqlite::memory:'));
        $this->expectException(ImportFailure::class);
        $connection->selectOne('SELECT 1');
    }
}
