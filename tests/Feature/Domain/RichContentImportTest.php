<?php

namespace Tests\Feature\Domain;

use App\Support\LegacyImport\Importer;
use App\Support\LegacyImport\ImportFailure;
use App\Support\LegacyImport\Manifest;
use App\Support\LegacyImport\RichContentTransformer;
use App\Support\RichContent\ContentPolicy;
use App\Support\RichContent\SyntheticImportTransformer;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Tests\Support\LegacyFixture;
use Tests\TestCase;

final class RichContentImportTest extends TestCase
{
    use DatabaseMigrations;

    private function source(): LegacyFixture
    {
        $source = new LegacyFixture;
        $source->data['books'][5]['body'] = '<p onclick="evil()">Safe <strong>body</strong><script>evil()</script></p>';
        $source->data['books'][5]['teaser'] = '';
        $source->data['books'][5]['sample'] = null;
        $source->data['books'][5]['links'] = '<p><a href="javascript:evil()">Keep text</a></p>';

        return $source;
    }

    private function manifest(LegacyFixture $source, SyntheticImportTransformer $adapter): Manifest
    {
        return new Manifest(array_replace($source->manifestData(), ['transformer_version' => $adapter->version()]));
    }

    public function test_real_importer_inspection_is_nonwriting_and_apply_repeat_is_canonical(): void
    {
        $source = $this->source();
        $adapter = new SyntheticImportTransformer(new ContentPolicy);
        $manifest = $this->manifest($source, $adapter);
        $importer = new Importer(DB::connection(), LegacyFixture::KEY, $adapter);
        $importer->inspect($source, $manifest);
        foreach (['books', 'legacy_import_runs', 'legacy_import_maps', 'legacy_import_exceptions'] as $table) {
            $this->assertSame(0, DB::table($table)->count());
        }
        $run = $importer->run($source, $manifest);
        $this->assertSame('<p>Safe <strong>body</strong></p>', DB::table('books')->value('body'));
        $this->assertSame('<p><a>Keep text</a></p>', DB::table('books')->value('links'));
        $this->assertSame('', DB::table('books')->value('teaser'));
        $this->assertNull(DB::table('books')->value('sample'));
        $before = DB::table('legacy_import_maps')->orderBy('id')->get()->toJson();
        $this->assertSame($run, $importer->run($source, $manifest));
        $importer->inspect($source, $manifest);
        $this->assertSame($before, DB::table('legacy_import_maps')->orderBy('id')->get()->toJson());
        $this->assertSame(1, DB::table('legacy_import_runs')->count());
    }

    public function test_real_importer_resumes_the_same_immutable_policy_without_double_transforming(): void
    {
        $source = $this->source();
        $adapter = new SyntheticImportTransformer(new ContentPolicy);
        $manifest = $this->manifest($source, $adapter);
        try {
            (new Importer(DB::connection(), LegacyFixture::KEY, $adapter, static function (string $stage, string $table): void {
                if ($stage === 'after_batch_commit' && $table === 'books') {
                    throw new \RuntimeException('synthetic interruption');
                }
            }))->run($source, $manifest);
            $this->fail('Missing synthetic interruption.');
        } catch (ImportFailure) {
            $this->assertSame('<p>Safe <strong>body</strong></p>', DB::table('books')->value('body'));
            $this->assertSame(0, DB::table('orders')->count());
        }
        $id = (int) DB::table('legacy_import_runs')->value('id');
        (new Importer(DB::connection(), LegacyFixture::KEY, $adapter))->run($source, $manifest, $id);
        $this->assertSame(1, DB::table('books')->count());
        $this->assertSame(1, DB::table('orders')->count());
        $this->assertSame('<p>Safe <strong>body</strong></p>', DB::table('books')->value('body'));
    }

    public function test_changed_policy_even_with_approval_reference_cannot_resume_or_repeat(): void
    {
        $source = $this->source();
        $original = new SyntheticImportTransformer(new ContentPolicy);
        (new Importer(DB::connection(), LegacyFixture::KEY, $original))->run($source, $this->manifest($source, $original));
        $changed = new SyntheticImportTransformer(new ContentPolicy(maxDepth: 31));
        $before = DB::table('books')->get()->toJson();
        try {
            (new Importer(DB::connection(), LegacyFixture::KEY, $changed))->run($source, $this->manifest($source, $changed));
            $this->fail('Policy drift accepted.');
        } catch (ImportFailure $failure) {
            $this->assertStringContainsString('source_or_policy_drift', $failure->getMessage());
            $this->assertSame($before, DB::table('books')->get()->toJson());
        }
    }

    public function test_over_limit_content_blocks_preflight_without_writing_or_leaking_source(): void
    {
        $source = $this->source();
        $source->data['books'][5]['body'] = str_repeat('synthetic sensitive text ', 20);
        $adapter = new SyntheticImportTransformer(new ContentPolicy(maxBytes: 64));
        try {
            (new Importer(DB::connection(), LegacyFixture::KEY, $adapter))->inspect($source, $this->manifest($source, $adapter));
            $this->fail('Oversized source accepted.');
        } catch (ImportFailure $failure) {
            $this->assertStringContainsString('rich_content_byte_limit', $failure->getMessage());
            $this->assertStringNotContainsString('synthetic sensitive text', $failure->getMessage());
            $this->assertSame(0, DB::table('books')->count());
            $this->assertSame(0, DB::table('legacy_import_runs')->count());
        }
    }

    public function test_operational_defaults_and_unapproved_fallback_remain_unactivated(): void
    {
        $this->assertFalse(config('legacy_import.enabled'));
        $this->assertFalse(config('legacy_import.write_enabled'));
        $this->assertFalse(config('legacy_import.allow_production'));
        $this->assertFalse(app()->bound(RichContentTransformer::class));
        $this->artisan('legacy:import')->assertFailed();
    }
}
