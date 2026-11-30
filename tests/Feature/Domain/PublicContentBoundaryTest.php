<?php

namespace Tests\Feature\Domain;

use App\Data\PublicContent\ContractSchema;
use App\Data\PublicContent\PublicLink;
use App\Enums\Locale;
use App\Support\Media\VerifiedMedia;
use App\Support\PublicContent\CategorySelection;
use App\Support\PublicContent\ContentAlias;
use App\Support\PublicContent\ContentKind;
use App\Support\PublicContent\Lookup;
use App\Support\PublicContent\PageLocalePolicy;
use App\Support\PublicContent\PublicContentQuery;
use App\Support\PublicContent\RetailerLinks;
use App\Support\PublicContent\SectionBinding;
use App\Support\PublicContent\TargetRegistry;
use App\Support\PublicContent\TaxonomyQuery;
use App\Support\RichContent\ContentPolicy;
use DateTimeImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

final class PublicContentBoundaryTest extends TestCase
{
    use RefreshDatabase;

    private function lookup(string $slug = 'visible'): Lookup
    {
        return new Lookup(ContentKind::Book, 'catalog', $slug, Locale::English, ['', 'en'], CategorySelection::unrestricted());
    }

    /** @param list<ContentAlias> $aliases */
    private function resolver(array $aliases = [], ?ContentPolicy $policy = null): PublicContentQuery
    {
        return new PublicContentQuery(DB::connection(), new TargetRegistry([
            new SectionBinding('catalog', ContentKind::Book, '/catalog', '1'),
            new SectionBinding('pages', ContentKind::Page, '/pages', pageKeys: ['about']),
        ], $aliases), $policy ?? new ContentPolicy, new DateTimeImmutable('2026-01-01T12:00:00+00:00'));
    }

    private function book(bool $published = true, string $slug = 'visible'): int
    {
        return DB::table('books')->insertGetId(['title' => 'Synthetic', 'slug' => $slug, 'published' => $published, 'published_at' => '2025-01-01 00:00:00', 'language' => 'en']);
    }

    public function test_aliases_recheck_visibility_collisions_and_reject_chains(): void
    {
        $aliases = [new ContentAlias(ContentKind::Book, 'catalog', 'old', 'visible')];
        $query = $this->resolver($aliases);
        $this->book(false);
        $this->assertSame('not_found', $query->detail($this->lookup('old'))->status->value);
        DB::table('books')->update(['published' => true]);
        $result = $query->detail($this->lookup('old'));
        $this->assertSame('approved_redirect', $result->status->value);
        $this->assertSame('/catalog/visible', $result->redirect);
        $this->assertNull($result->content);
        $this->assertSame('unconfigured', $this->resolver([
            ...$aliases, new ContentAlias(ContentKind::Book, 'catalog', 'visible', 'other'),
        ])->detail($this->lookup('old'))->status->value);
        $this->book();
        $this->assertSame('ambiguous', $query->detail($this->lookup('old'))->status->value);
    }

    public function test_media_requires_evidence_and_keeps_file_download_identity_and_exact_bytes(): void
    {
        $this->book(false, 'synthetic-earlier-draft');
        $bookId = $this->book();
        DB::table('books')->update(['cover' => 'covers/unverified.jpg']);
        foreach (['files', 'downloads'] as $table) {
            DB::table($table)->insert(['id' => 1, 'filename' => 'Supplied name', 'filepath' => 'public/files/Synthetic file.pdf', 'filemime' => 'UNTRUSTED', 'filesize' => 0]);
        }
        DB::table('book_file')->insert(['book_id' => $bookId, 'file_id' => 1]);
        DB::table('book_download')->insert(['book_id' => $bookId, 'download_id' => 1]);
        $unverified = $this->resolver()->detail($this->lookup())->content->toArray();
        $this->assertNull($unverified['image']);
        $this->assertSame([], $unverified['files']);
        $policy = new ContentPolicy(verifiedMedia: [
            new VerifiedMedia('files:1', 'public/files/Synthetic file.pdf', 'download', 'application/pdf', 'pdf', '9007199254740993'),
            new VerifiedMedia('downloads:1', 'public/files/Synthetic file.pdf', 'download', 'application/pdf', 'pdf', '9007199254740993'),
        ]);
        $data = $this->resolver(policy: $policy)->detail($this->lookup())->content->toArray();
        $this->assertSame('file', $data['files'][0]['kind']);
        $this->assertSame('download', $data['downloads'][0]['kind']);
        $this->assertSame('9007199254740993', $data['files'][0]['bytes']);
        $this->assertSame('/storage/public/files/Synthetic%20file.pdf', $data['files'][0]['url']);
        $this->assertNull($data['files'][0]['alt']);
        $this->assertStringNotContainsString('filepath', json_encode($data, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('UNTRUSTED', json_encode($data, JSON_THROW_ON_ERROR));
    }

    public function test_page_language_selection_is_separate_explicit_and_never_falls_back(): void
    {
        DB::table('pages')->insert(['page_key' => 'about', 'name_sk' => 'Slovak', 'name_en' => '', 'body_sk' => '<p>SK</p>', 'body_en' => null]);
        $page = $this->resolver()->detail(new Lookup(ContentKind::Page, 'pages', 'about', Locale::English, ['en'], CategorySelection::unrestricted()))->content;
        $selected = (new PageLocalePolicy(Locale::English))->select($page);
        $this->assertSame('', $selected->name());
        $this->assertNull($selected->body());
        $selected = (new PageLocalePolicy(Locale::Slovak))->select($page);
        $this->assertSame('Slovak', $selected->name());
        $this->assertSame('<p>SK</p>', $selected->body()['html']);
        $this->assertSame('{}', json_encode($selected, JSON_THROW_ON_ERROR));
    }

    public function test_taxonomy_allowlists_active_scoped_fields_and_ignores_database_targets(): void
    {
        DB::table('navigations')->insert(['id' => 1, 'section_key' => 'catalog', 'name_sk' => 'SK', 'name_en' => '', 'component' => 'Untrusted/Component', 'route' => 'untrusted', 'position' => 0]);
        foreach ([10 => true, 11 => false] as $id => $active) {
            DB::table('categories')->insert(['id' => $id, 'navigation_id' => 1, 'is_dynamic' => true, 'name_sk' => 'SK', 'name_en' => '', 'url' => 'category-'.$id, 'active' => $active, 'position' => -1]);
        }
        $query = new TaxonomyQuery(DB::connection(), new TargetRegistry([new SectionBinding('catalog', ContentKind::Book, '/catalog', '1')]));
        $data = $query->navigation(ContentKind::Book, 'catalog', Locale::English)->toArray();
        ContractSchema::assert('Navigation', $data);
        $this->assertCount(1, $data['categories']);
        $this->assertSame('/catalog/category-10', $data['categories'][0]['url']);
        $this->assertSame('', $data['categories'][0]['nameEn']);
        $this->assertStringNotContainsString('Untrusted', json_encode($data, JSON_THROW_ON_ERROR));
        $this->assertNull($query->navigation(ContentKind::Book, 'journal', Locale::English));
    }

    public function test_editorial_links_cannot_certify_storage_and_retailers_are_explicit(): void
    {
        foreach (['/storage/files/a.pdf', '/%73torage/files/a.pdf', 'javascript:alert(1)', '//example.test/file'] as $url) {
            $this->assertNull(PublicLink::editorial('Synthetic', $url, new ContentPolicy), $url);
        }
        $link = PublicLink::editorial('Supplied label', 'https://example.test/book', new ContentPolicy);
        $this->assertSame(['label' => 'Supplied label', 'url' => 'https://example.test/book', 'external' => true], $link->toArray());
        $this->assertSame([], RetailerLinks::fromStored(null, new ContentPolicy)->links());
        $this->assertSame($link->toArray(), RetailerLinks::fromStored('[{"eshop_name":"Supplied label","link":"https://example.test/book"}]', new ContentPolicy)->links()[0]->toArray());
    }

    public function test_request_ui_locale_controls_task_labels_not_content_language(): void
    {
        $this->book();
        DB::table('books')->update(['language' => '', 'body' => '<ul data-type="taskList"><li data-type="taskItem" data-checked="true"><p>Task</p></li></ul>']);
        $data = $this->resolver()->detail($this->lookup())->content->toArray();
        $this->assertSame('', $data['language']);
        $this->assertStringContainsString('Completed', $data['body']['html']);
    }

    public function test_native_database_collation_collision_never_selects_first(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            $this->markTestSkipped('Native utf8mb4_unicode_ci proof runs on parent-owned MySQL/MariaDB services.');
        }
        foreach (['Synthetic', 'synthetic'] as $slug) {
            $this->book(slug: $slug);
        }
        $this->assertSame('ambiguous', $this->resolver()->detail($this->lookup('SYNTHETIC'))->status->value);
    }

    public function test_current_media_origins_fence_retailer_links_through_the_real_detail_resolver(): void
    {
        $this->book();
        $origins = new ContentPolicy(storageOrigins: ['https://old.example.invalid']);
        $items = [
            ['eshop_name' => 'Blocked exact', 'link' => 'https://old.example.invalid/storage/unverified.pdf'],
            ['eshop_name' => 'Blocked case', 'link' => 'https://OLD.example.invalid/storage/unverified.pdf'],
            ['eshop_name' => 'Blocked encoded', 'link' => 'https://old.example.invalid/%73torage/unverified.pdf'],
            ['eshop_name' => 'Ordinary editorial host', 'link' => 'https://unrelated.example.invalid/storage/editorial.pdf'],
        ];
        $stored = json_encode($items, JSON_THROW_ON_ERROR);
        DB::table('books')->update(['eshop_links' => $stored]);
        $data = $this->resolver(policy: $origins)->detail($this->lookup())->content->toArray();
        $this->assertSame([['label' => 'Ordinary editorial host', 'url' => 'https://unrelated.example.invalid/storage/editorial.pdf', 'external' => true]], $data['retailerLinks']);
        $this->assertSame(3, RetailerLinks::fromStored($stored, $origins)->rejectedCount());
        foreach (array_slice($items, 0, 3) as $item) {
            $this->assertNull(PublicLink::editorial($item['eshop_name'], $item['link'], $origins));
        }
    }

    public function test_invisible_canonical_record_at_alias_source_never_redirects(): void
    {
        $this->book();
        $this->book(false, 'old');
        $query = $this->resolver([new ContentAlias(ContentKind::Book, 'catalog', 'old', 'visible')]);
        $result = $query->detail($this->lookup('old'));
        $this->assertSame('ambiguous', $result->status->value);
        $this->assertNull($result->redirect);
    }
}
