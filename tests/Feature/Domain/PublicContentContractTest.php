<?php

namespace Tests\Feature\Domain;

use App\Data\PublicContent\ContractSchema;
use App\Enums\Locale;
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

final class PublicContentContractTest extends TestCase
{
    use RefreshDatabase;

    private function resolver(?TargetRegistry $registry = null): PublicContentQuery
    {
        return new PublicContentQuery(DB::connection(), $registry ?? new TargetRegistry([
            new SectionBinding('catalog', ContentKind::Book, '/catalog', '1'),
            new SectionBinding('journal', ContentKind::Blog, '/journal', '2'),
            new SectionBinding('events', ContentKind::Event, '/events'),
            new SectionBinding('directory', ContentKind::Person, '/directory'),
            new SectionBinding('pages', ContentKind::Page, '/pages', pageKeys: ['about']),
        ]), new ContentPolicy, new DateTimeImmutable('2026-01-01T12:00:00+00:00'));
    }

    private function lookup(ContentKind $kind = ContentKind::Book, string $slug = 'visible', ?string $section = null, ?int $type = null, ?CategorySelection $category = null): Lookup
    {
        return new Lookup($kind, $section ?? match ($kind) {
            ContentKind::Book => 'catalog', ContentKind::Blog => 'journal',
            ContentKind::Event => 'events', ContentKind::Person => 'directory', ContentKind::Page => 'pages',
        }, $slug, Locale::English, ['', 'en'], $category ?? CategorySelection::unrestricted(), $type);
    }

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([1 => 'catalog', 2 => 'journal', 3 => 'other'] as $id => $key) {
            DB::table('navigations')->insert(['id' => $id, 'section_key' => $key, 'name_sk' => 'Test', 'name_en' => 'Test', 'component' => 'Untrusted/Component', 'route' => 'untrusted', 'position' => 0]);
        }
    }

    public function test_exact_book_contract_preserves_decimal_null_zero_and_privacy(): void
    {
        DB::table('books')->insert(['id' => '9007199254740993', 'title' => '<em>Plain</em>', 'slug' => 'visible', 'published' => true, 'published_at' => '2025-12-31 12:00:00', 'language' => '', 'aspekt_price' => 0, 'common_price' => '9007199254740993', 'body' => '<p onclick="bad()">Safe</p><script>bad()</script>', 'legacy_user_id' => 99]);
        $result = $this->resolver()->detail($this->lookup());
        $this->assertSame('found', $result->status->value);
        $data = $result->content->toArray();
        ContractSchema::assert('BookDetail', $data);
        $this->assertSame('9007199254740993', $data['id']);
        $this->assertSame('0', $data['aspektPriceCents']);
        $this->assertSame('9007199254740993', $data['commonPriceCents']);
        $this->assertSame('', $data['language']);
        $this->assertSame('<em>Plain</em>', $data['title']);
        $this->assertNull($data['teaser']);
        $this->assertSame('<p>Safe</p>', $data['body']['html']);
        $this->assertSame(['html', 'policy'], array_keys($data['body']));
        $this->assertArrayNotHasKey('legacy_user_id', $data);
        $this->assertArrayNotHasKey('slug', $data);
        $this->assertArrayNotHasKey('published_at', $data);
    }

    public function test_visibility_language_schedule_and_duplicates_fail_closed_before_serialization(): void
    {
        foreach ([
            ['draft', false, '2025-01-01 00:00:00', 'en'],
            ['null', true, null, 'en'],
            ['future', true, '2027-01-01 00:00:00', 'en'],
            ['equal', true, '2026-01-01 12:00:00', 'en'],
            ['language', true, '2025-01-01 00:00:00', 'sk'],
        ] as [$slug, $published, $date, $language]) {
            DB::table('books')->insert(['title' => 'Synthetic', 'slug' => $slug, 'published' => $published, 'published_at' => $date, 'language' => $language]);
            $this->assertSame('not_found', $this->resolver()->detail($this->lookup(slug: $slug))->status->value);
        }
        foreach ([11, 12] as $id) {
            DB::table('books')->insert(['id' => $id, 'title' => 'Collision', 'slug' => 'collision', 'published' => true, 'published_at' => '2025-01-01 00:00:00', 'language' => 'en']);
        }
        $this->assertSame('ambiguous', $this->resolver()->detail($this->lookup(slug: 'collision'))->status->value);
        $this->assertSame('unconfigured', $this->resolver(new TargetRegistry)->detail($this->lookup())->status->value);
    }

    public function test_blog_section_category_and_person_type_are_explicit(): void
    {
        $blogId = DB::table('blogs')->insertGetId(['title' => 'Synthetic', 'slug' => 'visible', 'body' => '', 'blog_type_id' => 3, 'published' => true, 'publish_at' => '2025-01-01 00:00:00', 'language' => 'en']);
        $this->assertSame('not_found', $this->resolver()->detail($this->lookup(ContentKind::Blog))->status->value);
        DB::table('blogs')->update(['blog_type_id' => 2]);
        $this->assertSame('found', $this->resolver()->detail($this->lookup(ContentKind::Blog))->status->value);
        DB::table('categories')->insert(['id' => 20, 'navigation_id' => 2, 'is_dynamic' => true, 'name_sk' => 'Test', 'name_en' => 'Test', 'url' => 'test', 'active' => true, 'position' => 0]);
        $lookup = $this->lookup(ContentKind::Blog, category: CategorySelection::memberOf('20'));
        $this->assertSame('not_found', $this->resolver()->detail($lookup)->status->value);
        DB::table('blog_category')->insert(['blog_id' => $blogId, 'category_id' => 20]);
        $this->assertSame('found', $this->resolver()->detail($lookup)->status->value);
        DB::table('categories')->where('id', 20)->update(['active' => false]);
        $this->assertSame('not_found', $this->resolver()->detail($lookup)->status->value);
        DB::table('people')->insert(['title' => 'Synthetic', 'slug' => 'visible', 'teaser' => '', 'body' => '', 'type_id' => 7, 'published' => true, 'language' => 'en']);
        $this->assertSame('unconfigured', $this->resolver()->detail($this->lookup(ContentKind::Person))->status->value);
        $this->assertSame('not_found', $this->resolver()->detail($this->lookup(ContentKind::Person, type: 8))->status->value);
        $this->assertSame('found', $this->resolver()->detail($this->lookup(ContentKind::Person, type: 7))->status->value);
    }

    public function test_event_partial_dates_and_page_bilingual_null_empty_are_preserved(): void
    {
        DB::table('events')->insert(['title' => 'Synthetic', 'slug' => 'visible', 'body' => '', 'published' => true, 'language' => 'en', 'time_start' => '13:14:15']);
        $data = $this->resolver()->detail($this->lookup(ContentKind::Event))->content->toArray();
        $this->assertNull($data['dateStart']);
        $this->assertSame('13:14:15', $data['timeStart']);
        DB::table('pages')->insert(['page_key' => 'about', 'name_sk' => 'SK', 'name_en' => '', 'body_sk' => '<p>SK</p>', 'body_en' => null]);
        $page = $this->resolver()->detail($this->lookup(ContentKind::Page, slug: 'about'))->content;
        $this->assertSame('', $page->toArray()['nameEn']);
        $this->assertNull($page->toArray()['bodyEn']);
    }

    public function test_list_query_count_is_constant_and_selects_no_private_columns(): void
    {
        foreach (range(1, 12) as $id) {
            DB::table('books')->insert(['id' => $id, 'title' => 'Synthetic', 'slug' => 'book-'.$id, 'body' => 'Private list body', 'published' => true, 'published_at' => '2025-01-01 00:00:00', 'language' => 'en']);
        }
        DB::enableQueryLog();
        DB::flushQueryLog();
        $list = $this->resolver()->listing($this->lookup(), 12);
        $queries = DB::getQueryLog();
        DB::disableQueryLog();
        $this->assertCount(12, $list);
        $this->assertCount(1, $queries);
        $this->assertStringNotContainsString('legacy_user_id', $queries[0]['query']);
        $this->assertStringNotContainsString('"body"', $queries[0]['query']);
        foreach ($list as $item) {
            ContractSchema::assert('BookList', $item->toArray());
            $this->assertArrayNotHasKey('body', $item->toArray());
        }
    }

    public function test_shape_rejects_extras_invalid_dates_decimal_floats_and_nullability(): void
    {
        foreach ([
            ['RichValue', ['html' => '', 'policy' => 'rcm1-'.str_repeat('a', 64), 'issues' => []]],
            ['PublicLink', ['label' => 'x', 'url' => 'javascript:bad()', 'external' => false]],
            ['PageList', ['id' => 1.0, 'nameSk' => '', 'nameEn' => null, 'url' => null]],
            ['PageList', ['id' => '01', 'nameSk' => '', 'nameEn' => null, 'url' => null]],
            ['PersonList', ['id' => '1', 'title' => '', 'url' => null, 'language' => 'en', 'teaser' => null, 'image' => null, 'typeId' => 1]],
        ] as [$shape, $data]) {
            try {
                ContractSchema::assert($shape, $data);
                $this->fail('Invalid transport accepted');
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
