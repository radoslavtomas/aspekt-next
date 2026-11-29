<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class DatabaseIntegrityTest extends TestCase
{
    use RefreshDatabase;

    public function test_fresh_identity_defaults_are_unassigned_inactive_and_unique(): void
    {
        $user = User::factory()->create(['email' => 'unique-synthetic@example.test'])->fresh();
        $this->assertNull($user->role);
        $this->assertFalse($user->is_active);
        $this->assertSame(0, $user->staff_auth_version);
        $this->expectException(QueryException::class);
        User::factory()->create(['email' => 'unique-synthetic@example.test']);
    }

    public function test_transaction_rollbacks_leave_no_partial_identity(): void
    {
        try {
            DB::transaction(function (): void {
                User::factory()->create(['email' => 'rollback-synthetic@example.test']);
                throw new \RuntimeException('Synthetic rollback');
            });
        } catch (\RuntimeException $exception) {
            $this->assertSame('Synthetic rollback', $exception->getMessage());
        }
        $this->assertDatabaseMissing('users', ['email' => 'rollback-synthetic@example.test']);
    }
}
