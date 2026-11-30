<?php

namespace Tests\Feature\Domain;

use App\Data\PublicContent\ContractSchema;
use App\Enums\Locale;
use App\Models\Book;
use App\Support\Media\VerifiedMedia;
use App\Support\PublicContent\CategorySelection;
use App\Support\PublicContent\ContentKind;
use App\Support\PublicContent\Lookup;
use App\Support\PublicContent\PublicContentQuery;
use App\Support\PublicContent\SectionBinding;
use App\Support\PublicContent\TargetRegistry;
use App\Support\RichContent\ContentPolicy;
use DateTimeImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class PublicContentCoverageTest extends TestCase
{
    use RefreshDatabase;

    private function resolver(): PublicContentQuery
    {
        return new PublicContentQuery(DB::connection(), new TargetRegistry(array_map(
            fn (ContentKind $kind): SectionBinding => new SectionBinding($kind->value, $kind, '/'.$kind->value, $kind === ContentKind::Blog ? '1' : null, ['visible']),
            ContentKind::cases(),
        )), new ContentPolicy, new DateTimeImmutable('2026-01-01T12:00:00+00:00'));
    }

    private function lookup(ContentKind $kind): Lookup
    {
        return new Lookup($kind, $kind->value, 'visible', Locale::Slovak, ['', 'sk'], CategorySelection::unrestricted(), 7);
    }

    public function test_all_ten_dtos_are_assembled_from_scoped_database_records_with_bounded_queries(): void
    {
        DB::table('navigations')->insert(['id' => 1, 'section_key' => 'blogs', 'name_sk' => 'SK', 'name_en' => '', 'component' => 'ignored', 'route' => 'ignored', 'position' => 0]);
        DB::table('books')->insert(['title' => 'Synthetic', 'slug' => 'visible', 'published' => true, 'published_at' => '2025-01-01 00:00:00', 'language' => '', 'body' => '<p>Book</p>', 'eshop_links' => '[{"eshop_name":"Bookshop","link":"https://example.test/book"}]']);
        DB::table('blogs')->insert(['title' => 'Synthetic', 'slug' => 'visible', 'blog_type_id' => 1, 'published' => true, 'publish_at' => '2025-01-01 00:00:00', 'language' => '', 'body' => '<p>Blog</p>']);
        DB::table('events')->insert(['title' => 'Synthetic', 'slug' => 'visible', 'published' => true, 'language' => '', 'body' => '<p>Event</p>', 'date_end' => '2024-02-29', 'time_start' => '00:00:00']);
        DB::table('people')->insert(['title' => 'Synthetic', 'slug' => 'visible', 'published' => true, 'type_id' => 7, 'language' => '', 'teaser' => '', 'body' => '<p>Person</p>']);
        DB::table('pages')->insert(['page_key' => 'visible', 'name_sk' => 'Synthetic', 'name_en' => '', 'body_sk' => '<p>Page</p>', 'body_en' => '']);
        foreach (ContentKind::cases() as $kind) {
            DB::enableQueryLog();
            DB::flushQueryLog();
            $detail = $this->resolver()->detail($this->lookup($kind));
            $queryCount = count(DB::getQueryLog());
            DB::disableQueryLog();
            $this->assertSame('found', $detail->status->value, $kind->value);
            ContractSchema::assert($kind->contract().'Detail', $detail->content->toArray());
            $this->assertSame(in_array($kind, [ContentKind::Book, ContentKind::Blog], true) ? 3 : 1, $queryCount);
            $list = $this->resolver()->listing($this->lookup($kind), 10);
            $this->assertCount(1, $list);
            ContractSchema::assert($kind->contract().'List', $list[0]->toArray());
            $this->assertArrayNotHasKey('body', $list[0]->toArray());
            $this->assertArrayNotHasKey('bodySk', $list[0]->toArray());
            $this->assertArrayNotHasKey('files', $list[0]->toArray());
            $this->assertSame($kind->component(), $detail->component);
        }
        $book = $this->resolver()->detail($this->lookup(ContentKind::Book))->content->toArray();
        $this->assertSame([['label' => 'Bookshop', 'url' => 'https://example.test/book', 'external' => true]], $book['retailerLinks']);
        $this->assertSame([], Book::query()->firstOrFail()->toArray());
        $this->assertSame('[]', json_encode(Book::query()->firstOrFail(), JSON_THROW_ON_ERROR));
    }

    public function test_hidden_or_other_language_collision_never_becomes_a_canonical_detail_or_list_url(): void
    {
        DB::table('books')->insert(['title' => 'Visible', 'slug' => 'visible', 'published' => true, 'published_at' => '2025-01-01 00:00:00', 'language' => 'sk']);
        DB::table('books')->insert(['title' => 'Hidden', 'slug' => 'visible', 'published' => false, 'published_at' => null, 'language' => 'en']);
        $this->assertSame('ambiguous', $this->resolver()->detail($this->lookup(ContentKind::Book))->status->value);
        $list = $this->resolver()->listing($this->lookup(ContentKind::Book), 10);
        $this->assertCount(1, $list);
        $this->assertNull($list[0]->toArray()['url']);
    }

    public function test_alias_urls_and_code_targets_reject_external_destinations(): void
    {
        foreach (['https://example.test', '//example.test', '/storage', '/storage/files', '/admin/../books'] as $prefix) {
            try {
                new SectionBinding('books', ContentKind::Book, $prefix);
                $this->fail('Unsafe code-backed prefix accepted');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_attachment_row_budget_fails_closed_without_partial_serialization(): void
    {
        DB::table('books')->insert(['id' => 1, 'title' => 'Synthetic', 'slug' => 'visible', 'published' => true, 'published_at' => '2025-01-01 00:00:00', 'language' => 'sk']);
        foreach (range(1, 101) as $id) {
            DB::table('files')->insert(['id' => $id, 'filename' => 'Synthetic', 'filepath' => 'files/synthetic-'.$id.'.pdf', 'filemime' => 'application/pdf', 'filesize' => 1]);
            DB::table('book_file')->insert(['book_id' => 1, 'file_id' => $id]);
        }
        $result = $this->resolver()->detail($this->lookup(ContentKind::Book));
        $this->assertSame('not_found', $result->status->value);
        $this->assertNull($result->content);
        $this->assertSame('[]', json_encode($result, JSON_THROW_ON_ERROR));
    }

    public function test_large_synthetic_policy_preserves_null_fields_and_request_locale_isolation(): void
    {
        $verified = [];
        $missing = [];
        foreach (range(1, 2500) as $id) {
            $verified[] = new VerifiedMedia('files:'.$id, 'files/verified-'.$id.'.pdf', 'download', 'application/pdf', 'pdf', '1');
            $missing[] = 'files/missing-'.$id.'.pdf';
        }
        $policy = new ContentPolicy(verifiedMedia: $verified, missingKeys: $missing, renderLocale: Locale::Slovak);
        foreach (range(1, 10) as $id) {
            DB::table('books')->insert(['title' => 'Synthetic', 'slug' => 'synthetic-'.$id, 'published' => true, 'published_at' => '2025-01-01 00:00:00', 'language' => '', 'teaser' => null]);
        }
        $targets = new TargetRegistry([new SectionBinding('books', ContentKind::Book, '/books')]);
        $query = new PublicContentQuery(DB::connection(), $targets, $policy, new DateTimeImmutable('2026-01-01T12:00:00+00:00'));
        $lookup = new Lookup(ContentKind::Book, 'books', 'synthetic-1', Locale::English, [''], CategorySelection::unrestricted());
        $records = $query->listing($lookup, 10);
        $this->assertCount(10, $records);
        foreach ($records as $record) {
            $this->assertNull($record->toArray()['teaser']);
            $this->assertSame('', $record->toArray()['language']);
        }
        $this->assertSame(Locale::Slovak, $policy->renderLocale);
        $this->assertSame('[]', json_encode($policy, JSON_THROW_ON_ERROR));
        $this->assertSame($policy, $policy->withRenderLocale(Locale::Slovak));
        $localized = $policy->withRenderLocale(Locale::English);
        $this->assertSame($localized, $localized->withRenderLocale(Locale::English));
    }
}
