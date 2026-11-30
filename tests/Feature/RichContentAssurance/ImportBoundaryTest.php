<?php

namespace Tests\Feature\RichContentAssurance;

use App\Support\LegacyImport\Importer;
use App\Support\LegacyImport\ImportFailure;
use App\Support\LegacyImport\Manifest;
use App\Support\LegacyImport\Registry;
use App\Support\Media\VerifiedMedia;
use App\Support\RichContent\ContentPolicy;
use App\Support\RichContent\SyntheticImportTransformer;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Tests\Support\LegacyFixture;
use Tests\TestCase;

/**
 * RCM-005/TST-001: executable unchanged on SQLite and parent-owned SQL engines.
 * No source adapter, actual media objects, credentials or operational activation.
 */
final class ImportBoundaryTest extends TestCase
{
    use DatabaseMigrations;

    public function test_every_registered_rich_field_is_canonical_in_the_database_and_repeat_is_nonmutating(): void
    {
        $source = $this->source();
        $adapter = new SyntheticImportTransformer(new ContentPolicy);
        $manifest = $this->manifest($source, $adapter);
        $importer = $this->importer($adapter);
        $run = $importer->run($source, $manifest);
        $seen = [];
        foreach (Registry::tables() as $table) {
            foreach (Registry::richFields($table) as $column) {
                $persisted = DB::table($table)->value($column);
                $dom = HTMLDocument::createFromString('<!doctype html><html><body>'.$persisted.'</body></html>', LIBXML_NOERROR, 'UTF-8');
                $this->assertSame('Synthetic '.$table.'.'.$column.' retained', $dom->body->textContent);
                $this->assertSame('retained', $dom->querySelector('strong')->textContent);
                $this->assertSame(0, $dom->querySelectorAll('script, img, iframe, [onclick], [href]')->length);
                $seen[] = $table.'.'.$column;
            }
        }
        $this->assertCount(17, $seen, 'A changed rich-field inventory requires explicit assurance review.');
        $before = $this->snapshot();
        $this->assertSame($run, $importer->run($source, $manifest));
        $importer->inspect($source, $manifest);
        $this->assertSame($before, $this->snapshot());
        Mail::assertNothingSent();
        Mail::assertNothingQueued();
        Http::assertNothingSent();
    }

    public function test_inspection_issues_no_mutating_sql_even_if_a_transaction_could_hide_it(): void
    {
        $source = $this->source();
        $adapter = new SyntheticImportTransformer(new ContentPolicy);
        $before = $this->snapshot();
        $mutations = [];
        $observing = true;
        DB::listen(static function ($query) use (&$mutations, &$observing): void {
            if ($observing && ! preg_match('/^\s*(SELECT|SHOW|PRAGMA)\b/i', $query->sql)) {
                $mutations[] = $query->sql;
            }
        });
        try {
            $report = $this->importer($adapter)->inspect($source, $this->manifest($source, $adapter));
        } finally {
            $observing = false;
        }
        $this->assertSame([], $mutations);
        $this->assertSame($before, $this->snapshot());
        foreach (['pages', 'books', 'blogs', 'events', 'people', 'translations'] as $table) {
            $this->assertSame(1, $report['canonical'][$table]);
        }
    }

    public function test_invalid_late_registered_profile_blocks_all_writes_not_just_the_offending_row(): void
    {
        $source = $this->source();
        $source->data['people'][8]['teaser'] = '<table><tr><td>Synthetic invalid compact content</td></tr></table>';
        $adapter = new SyntheticImportTransformer(new ContentPolicy);
        $before = $this->snapshot();
        foreach (['inspect', 'run'] as $operation) {
            try {
                $this->importer($adapter)->{$operation}($source, $this->manifest($source, $adapter));
                $this->fail('Compact structure was silently lost or imported.');
            } catch (ImportFailure $failure) {
                $this->assertStringContainsString('rich_content_profile_structure', $failure->getMessage());
                $this->assertStringNotContainsString('Synthetic invalid compact content', $failure->getMessage());
                $this->assertNull($failure->getPrevious());
            }
            $this->assertSame($before, $this->snapshot());
        }
    }

    public function test_interrupted_import_cannot_resume_under_changed_media_evidence_and_original_policy_still_resumes(): void
    {
        $source = $this->source();
        $adapter = new SyntheticImportTransformer(new ContentPolicy);
        $manifest = $this->manifest($source, $adapter);
        $injected = false;
        try {
            (new Importer(DB::connection(), LegacyFixture::KEY, $adapter, static function (string $stage, string $table) use (&$injected): void {
                if ($stage === 'after_batch_commit' && $table === 'books') {
                    $injected = true;
                    throw new \RuntimeException('Synthetic assurance interruption');
                }
            }))->run($source, $manifest);
            $this->fail('Interruption hook was not executed.');
        } catch (ImportFailure) {
            $this->assertTrue($injected);
        }
        $run = (int) DB::table('legacy_import_runs')->value('id');
        $this->assertSame(1, DB::table('books')->count());
        $this->assertSame(0, DB::table('people')->count());
        $before = $this->snapshot();
        $evidence = new VerifiedMedia('files:1', 'newly-approved.jpg', 'image', 'image/jpeg', 'jpg', '12');
        $changed = new SyntheticImportTransformer(new ContentPolicy(verifiedMedia: [$evidence]));
        try {
            $this->importer($changed)->run($source, $this->manifest($source, $changed), $run);
            $this->fail('Changed verification evidence bypassed immutable import policy.');
        } catch (ImportFailure $failure) {
            $this->assertStringContainsString('source_or_policy_drift', $failure->getMessage());
        }
        $this->assertSame($before, $this->snapshot());
        $this->assertSame($run, $this->importer($adapter)->run($source, $manifest, $run));
        $completed = $this->snapshot();
        $this->assertSame(1, DB::table('people')->count());
        $this->assertSame($run, $this->importer($adapter)->run($source, $manifest));
        $this->assertSame($completed, $this->snapshot());
    }

    public function test_direct_target_html_edit_is_not_laundered_by_repeat_or_nonwriting_inspection(): void
    {
        $source = $this->source();
        $adapter = new SyntheticImportTransformer(new ContentPolicy);
        $manifest = $this->manifest($source, $adapter);
        $this->importer($adapter)->run($source, $manifest);
        DB::table('books')->where('id', 5)->update(['body' => '<script>syntheticTargetEdit()</script>']);
        $before = $this->snapshot();
        foreach (['inspect', 'run'] as $operation) {
            try {
                $this->importer($adapter)->{$operation}($source, $manifest);
                $this->fail('Unexpected direct target edit was accepted.');
            } catch (ImportFailure $failure) {
                $this->assertStringNotContainsString('syntheticTargetEdit', $failure->getMessage());
            }
            $this->assertSame($before, $this->snapshot());
        }
    }

    private function source(): LegacyFixture
    {
        $source = new LegacyFixture;
        $source->add('pages', ['id' => 3, 'name_sk' => 'Synthetic page']);
        $source->add('translations', ['id' => 4, 'key' => 'synthetic-rich', 'active' => 1]);
        $source->add('blogs', ['id' => 6, 'blog_type_id' => 4, 'title' => 'Synthetic blog', 'featured' => 0, 'published' => 1, 'language' => '', 'publish_at' => '2020-01-02 03:04:05']);
        $source->add('events', ['id' => 7, 'title' => 'Synthetic event', 'featured' => 0, 'published' => 1, 'language' => 'sk']);
        $source->add('people', ['id' => 8, 'type_id' => 2, 'title' => 'Synthetic person', 'published' => 1, 'language' => 'en']);
        foreach (Registry::tables() as $table) {
            foreach ($source->data[$table] as $id => $row) {
                foreach (Registry::richFields($table) as $column) {
                    $source->data[$table][$id][$column] = '<p onclick="synthetic()">Synthetic '.$table.'.'.$column.' <strong>retained</strong><script>synthetic()</script></p>';
                }
            }
        }

        return $source;
    }

    private function importer(SyntheticImportTransformer $adapter): Importer
    {
        return new Importer(DB::connection(), LegacyFixture::KEY, $adapter);
    }

    private function manifest(LegacyFixture $source, SyntheticImportTransformer $adapter): Manifest
    {
        return new Manifest(array_replace($source->manifestData(), ['transformer_version' => $adapter->version()]));
    }

    /** @return array<string, string> */
    private function snapshot(): array
    {
        $snapshot = [];
        foreach ([...Registry::tables(), 'legacy_import_runs', 'legacy_import_maps', 'legacy_import_exceptions'] as $table) {
            $snapshot[$table] = DB::table($table)->orderBy('id')->get()->toJson();
        }

        return $snapshot;
    }
}
