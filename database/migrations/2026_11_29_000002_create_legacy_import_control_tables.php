<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('legacy_import_runs', function (Blueprint $t): void {
            $t->id();
            $t->string('source_namespace', 100)->index();
            $t->string('active_namespace', 100)->nullable()->unique();
            $t->char('snapshot_digest', 64);
            $t->char('policy_digest', 64);
            $t->char('inventory_digest', 64);
            $t->char('committed_digest', 64);
            $t->string('policy_version', 80);
            $t->string('schema_version', 80);
            $t->string('session_timezone', 10);
            $t->string('approval_ref', 100);
            $t->string('status', 30);
            $t->string('stage', 50);
            $t->json('checkpoints');
            $t->json('counts');
            $t->timestamps();
        });
        Schema::create('legacy_import_maps', function (Blueprint $t): void {
            $t->id();
            $t->string('source_namespace', 100);
            $t->string('source_table', 40);
            $t->string('source_key', 30);
            $t->string('target_table', 40)->nullable();
            $t->unsignedBigInteger('target_key')->nullable();
            $t->char('source_digest', 64);
            $t->char('target_digest', 64)->nullable();
            $t->string('disposition', 30);
            $t->foreignId('last_run_id')->constrained('legacy_import_runs')->restrictOnDelete();
            $t->unique(['source_namespace', 'source_table', 'source_key'], 'legacy_import_source_identity');
            $t->index(['target_table', 'target_key'], 'legacy_import_target_identity');
        });
        Schema::create('legacy_import_exceptions', function (Blueprint $t): void {
            $t->id();
            $t->foreignId('run_id')->constrained('legacy_import_runs')->restrictOnDelete();
            $t->string('source_table', 40);
            $t->string('source_key', 30);
            $t->string('reason', 60);
            $t->string('approval_ref', 100);
            $t->string('disposition', 30);
            $t->unique(['run_id', 'source_table', 'source_key']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('legacy_import_exceptions');
        Schema::dropIfExists('legacy_import_maps');
        Schema::dropIfExists('legacy_import_runs');
    }
};
