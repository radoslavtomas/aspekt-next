<?php

namespace Tests\Feature\LegacyImportAssurance;

use App\Support\LegacyImport\Importer;
use App\Support\LegacyImport\ImportFailure;
use App\Support\LegacyImport\Manifest;
use Illuminate\Foundation\Testing\DatabaseMigrations;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\LegacyFixture;
use Tests\TestCase;

class CommittedEvidenceTest extends TestCase
{
    use DatabaseMigrations;

    public function test_completed_import_cannot_hide_deleted_history_by_deleting_its_map_too(): void
    {
        $fixture = new LegacyFixture;
        $manifest = $fixture->manifest();
        $importer = new Importer(DB::connection(), LegacyFixture::KEY, $fixture);
        $importer->run($fixture, $manifest);
        DB::table('order_comments')->where('id', 61)->delete();
        DB::table('legacy_import_maps')->where('source_table', 'order_comments')->where('source_key', '61')->delete();
        $this->mustRejectTampering(fn () => $importer->run($fixture, $manifest));
        $this->assertSame(0, DB::table('order_comments')->count(), 'Tampered history must not be silently recreated.');
    }

    /** @return iterable<string, array{string}> */
    public static function quarantineTampering(): iterable
    {
        yield 'deleted map' => ['delete_map'];
        yield 'deleted ledger' => ['delete_ledger'];
        yield 'changed approval' => ['approval_ref'];
        yield 'changed disposition' => ['disposition'];
        yield 'changed reason' => ['reason'];
    }

    #[DataProvider('quarantineTampering')]
    public function test_completed_quarantine_requires_exact_map_and_approved_exception_evidence(string $mutation): void
    {
        $fixture = new LegacyFixture;
        $fixture->add('book_file', ['id' => 90, 'book_id' => 999, 'file_id' => 999]);
        $data = $fixture->manifestData();
        $data['exceptions']['book_file'][90] = ['disposition' => 'quarantine', 'approval_ref' => 'synthetic-approved-orphan'];
        $manifest = new Manifest($data);
        $importer = new Importer(DB::connection(), LegacyFixture::KEY, $fixture);
        $importer->run($fixture, $manifest);
        if ($mutation === 'delete_map') {
            DB::table('legacy_import_maps')->where('source_table', 'book_file')->delete();
        } elseif ($mutation === 'delete_ledger') {
            DB::table('legacy_import_exceptions')->where('source_table', 'book_file')->delete();
        } else {
            DB::table('legacy_import_exceptions')->where('source_table', 'book_file')->update([$mutation => 'tampered']);
        }
        $before = DB::table('legacy_import_exceptions')->get()->all();
        $this->mustRejectTampering(fn () => $importer->inspect($fixture, $manifest));
        $this->mustRejectTampering(fn () => $importer->run($fixture, $manifest));
        $this->assertEquals($before, DB::table('legacy_import_exceptions')->get()->all());
    }

    private function mustRejectTampering(callable $operation): void
    {
        try {
            $operation();
            $this->fail('Missing or altered committed import evidence was accepted.');
        } catch (ImportFailure $exception) {
            $this->assertStringStartsWith('Legacy import blocked: ', $exception->getMessage());
            $this->assertNull($exception->getPrevious());
        }
    }
}
