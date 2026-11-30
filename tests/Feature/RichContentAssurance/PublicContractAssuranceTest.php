<?php

namespace Tests\Feature\RichContentAssurance;

use App\Enums\Locale;
use App\Support\PublicContent\CategorySelection;
use App\Support\PublicContent\ContentAlias;
use App\Support\PublicContent\ContentKind;
use App\Support\PublicContent\Lookup;
use App\Support\PublicContent\PublicContentQuery;
use App\Support\PublicContent\ResolutionStatus;
use App\Support\PublicContent\SectionBinding;
use App\Support\PublicContent\TargetRegistry;
use App\Support\RichContent\ContentPolicy;
use DateTimeImmutable;
use Dom\HTMLDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** RCM-004 frozen spec03 inventory; independent of implementation schema getters. */
final class PublicContractAssuranceTest extends TestCase
{
    use RefreshDatabase;

    /** @return iterable<string, array{ContentKind, list<string>, list<string>}> */
    public static function inventory(): iterable
    {
        $common = ['id', 'title', 'subtitle', 'url', 'language', 'teaser', 'image'];
        $book = [...$common, 'authors', 'isProduct', 'isEbook', 'aspektPriceCents'];
        $blog = [...$common, 'authors', 'sectionKey'];
        $event = [...$common, 'dateStart', 'dateEnd', 'timeStart', 'timeEnd', 'place'];
        $person = ['id', 'title', 'url', 'language', 'teaser', 'image', 'typeId'];
        $page = ['id', 'nameSk', 'nameEn', 'url'];
        yield 'book' => [ContentKind::Book, $book, [...$book, 'editors', 'translation', 'body', 'sample', 'links', 'commonPriceCents', 'pages', 'isbn', 'retailerLinks', 'files', 'downloads']];
        yield 'blog' => [ContentKind::Blog, $blog, [...$blog, 'authorsCite', 'body', 'links', 'files', 'downloads']];
        yield 'event' => [ContentKind::Event, $event, [...$event, 'body', 'links']];
        yield 'person' => [ContentKind::Person, $person, [...$person, 'body', 'links']];
        yield 'page' => [ContentKind::Page, $page, [...$page, 'bodySk', 'bodyEn']];
    }

    protected function setUp(): void
    {
        parent::setUp();
        foreach ([1 => 'catalog', 2 => 'journal', 3 => 'other'] as $id => $key) {
            DB::table('navigations')->insert(['id' => $id, 'section_key' => $key, 'name_sk' => 'Synthetic', 'name_en' => '', 'component' => 'Untrusted/Executable', 'route' => 'private-sentinel', 'position' => 0]);
        }
    }

    #[DataProvider('inventory')]
    public function test_all_list_detail_keys_match_frozen_inventory_and_rich_values_are_rendered(ContentKind $kind, array $listKeys, array $detailKeys): void
    {
        $this->seedKind($kind);
        $query = $this->resolver();
        $lookup = $this->lookup($kind);
        $detail = $query->detail($lookup);
        $this->assertSame(ResolutionStatus::Found, $detail->status);
        $data = json_decode(json_encode($detail->content, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame($detailKeys, array_keys($data));
        $list = $query->listing($lookup, 10);
        $this->assertCount(1, $list);
        $this->assertSame($listKeys, array_keys($list[0]->toArray()));
        $this->assertSame('101', $data['id']);
        $this->assertSame('[]', json_encode($detail, JSON_THROW_ON_ERROR));
        foreach (['user_id', 'legacy_user_id', 'published', 'published_at', 'publish_at', 'slug', 'component', 'route', 'created_at', 'settings', 'issues', 'assets', 'policy_context'] as $private) {
            $this->assertArrayNotHasKey($private, $data);
        }
        foreach (['teaser', 'body', 'bodySk'] as $field) {
            if (! isset($data[$field])) {
                continue;
            }
            $rich = $data[$field];
            $this->assertSame(['html', 'policy'], array_keys($rich));
            $this->assertMatchesRegularExpression('/^rcm1-[a-f0-9]{64}$/D', $rich['policy']);
            $dom = HTMLDocument::createFromString('<!doctype html><html><body>'.$rich['html'].'</body></html>', LIBXML_NOERROR, 'UTF-8');
            $this->assertSame(0, $dom->querySelectorAll('script, iframe, img, [onclick], [srcdoc]')->length);
            $this->assertStringContainsString('Synthetic retained', $dom->body->textContent);
        }
        if ($kind !== ContentKind::Page) {
            $this->assertSame('<img onerror="plainTextSentinel()">', $data['title']);
            $this->assertSame('', $data['language']);
        }
    }

    public function test_database_to_json_keeps_large_identifiers_signed_max_cents_and_null_zero_distinct(): void
    {
        $this->book('huge', ['id' => '9007199254740993', 'aspekt_price' => '9223372036854775807', 'common_price' => 0]);
        $this->book('null', ['id' => '9007199254740994', 'aspekt_price' => null, 'common_price' => null]);
        $large = $this->resolver()->detail($this->lookup(slug: 'huge'))->content->toArray();
        $null = $this->resolver()->detail($this->lookup(slug: 'null'))->content->toArray();
        $roundTrip = json_decode(json_encode($large, JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('9007199254740993', $roundTrip['id']);
        $this->assertSame('9223372036854775807', $roundTrip['aspektPriceCents']);
        $this->assertSame('0', $roundTrip['commonPriceCents']);
        $this->assertNull($null['aspektPriceCents']);
        $this->assertNull($null['commonPriceCents']);
        $this->assertFalse($large['isProduct']);
        $this->assertFalse($large['isEbook']);
    }

    public function test_hidden_or_wrong_language_duplicates_block_detail_and_list_canonical_url_even_through_alias(): void
    {
        $this->book('collision', ['id' => 101, 'language' => 'en']);
        $this->book('collision', ['id' => 102, 'published' => false, 'published_at' => null, 'language' => 'sk']);
        $query = $this->resolver([new ContentAlias(ContentKind::Book, 'catalog', 'old', 'collision')]);
        foreach (['collision', 'old'] as $slug) {
            $result = $query->detail($this->lookup(slug: $slug));
            $this->assertSame(ResolutionStatus::Ambiguous, $result->status);
            $this->assertNull($result->content);
            $this->assertNull($result->redirect);
        }
        $records = $query->listing($this->lookup(slug: 'collision'), 100);
        $this->assertCount(1, $records);
        $this->assertSame('101', $records[0]->toArray()['id']);
        $this->assertNull($records[0]->toArray()['url']);
    }

    public function test_alias_target_must_still_pass_schedule_language_and_category_and_chains_never_redirect(): void
    {
        $id = $this->book('target', ['published_at' => '2026-01-01 12:00:00']);
        $query = $this->resolver([new ContentAlias(ContentKind::Book, 'catalog', 'old', 'target')]);
        $this->assertSame(ResolutionStatus::NotFound, $query->detail($this->lookup(slug: 'old'))->status);
        DB::table('books')->where('id', $id)->update(['published_at' => '2026-01-01 11:59:59', 'language' => 'sk']);
        $this->assertSame(ResolutionStatus::NotFound, $query->detail($this->lookup(slug: 'old'))->status);
        DB::table('books')->where('id', $id)->update(['language' => 'en']);
        DB::table('categories')->insert(['id' => 8, 'navigation_id' => 1, 'name_sk' => 'Synthetic', 'name_en' => '', 'url' => 'member', 'active' => true, 'is_dynamic' => true, 'position' => 0]);
        $lookup = $this->lookup(slug: 'old', category: CategorySelection::memberOf('8'));
        $this->assertSame(ResolutionStatus::NotFound, $query->detail($lookup)->status);
        DB::table('book_category')->insert(['book_id' => $id, 'category_id' => 8]);
        $redirect = $query->detail($lookup);
        $this->assertSame(ResolutionStatus::Redirect, $redirect->status);
        $this->assertSame('/catalog/target', $redirect->redirect);
        $this->assertNull($redirect->content);
        foreach ([['active' => false], ['active' => true, 'is_dynamic' => false], ['is_dynamic' => true, 'navigation_id' => 3]] as $change) {
            DB::table('categories')->where('id', 8)->update($change);
            $this->assertSame(ResolutionStatus::NotFound, $query->detail($lookup)->status);
        }
        $chain = $this->resolver([
            new ContentAlias(ContentKind::Book, 'catalog', 'old', 'middle'),
            new ContentAlias(ContentKind::Book, 'catalog', 'middle', 'target'),
        ])->detail($this->lookup(slug: 'old'));
        $this->assertSame(ResolutionStatus::Unconfigured, $chain->status);
        $this->assertNull($chain->redirect);
    }

    public function test_list_limit_and_query_projection_bound_rows_before_hydrating_any_private_body_or_attachments(): void
    {
        foreach (range(1, 125) as $id) {
            $this->book('book-'.$id, ['id' => $id, 'body' => '<script>privateBodySentinel()</script>']);
        }
        foreach ([1, 7, 100] as $limit) {
            DB::enableQueryLog();
            DB::flushQueryLog();
            $items = $this->resolver()->listing($this->lookup(), $limit);
            $queries = DB::getQueryLog();
            DB::disableQueryLog();
            $this->assertCount($limit, $items);
            $this->assertCount(1, $queries);
            $sql = $queries[0]['query'];
            foreach (['legacy_user_id', 'user_id', 'body', 'sample', 'links', 'book_file', 'downloads'] as $private) {
                $this->assertStringNotContainsString($private, $sql);
            }
            $this->assertStringNotContainsString('privateBodySentinel', json_encode($items, JSON_THROW_ON_ERROR));
            $this->assertSame('1', $items[0]->toArray()['id']);
            $this->assertSame((string) $limit, $items[$limit - 1]->toArray()['id']);
        }
        foreach ([0, -1, 101] as $limit) {
            try {
                $this->resolver()->listing($this->lookup(), $limit);
                $this->fail('Unbounded listing accepted.');
            } catch (\InvalidArgumentException $failure) {
                $this->assertSame('invalid_public_list_limit', $failure->getMessage());
            }
        }
    }

    public function test_explicit_ui_locales_do_not_mutate_blank_content_language_or_each_others_render_policy(): void
    {
        $this->book('tasks', ['language' => '', 'body' => '<ul data-type="taskList"><li data-type="taskItem" data-checked="true"><p>Done</p></li></ul>']);
        $policy = new ContentPolicy(renderLocale: Locale::Slovak);
        $query = $this->resolver(policy: $policy);
        $fingerprint = $policy->fingerprint();
        foreach ([Locale::English, Locale::Slovak, Locale::English] as $locale) {
            $lookup = new Lookup(ContentKind::Book, 'catalog', 'tasks', $locale, [''], CategorySelection::unrestricted());
            $data = $query->detail($lookup)->content->toArray();
            $this->assertSame('', $data['language']);
            $this->assertStringContainsString($locale === Locale::English ? 'Completed task: ' : 'Dokončená úloha: ', $data['body']['html']);
            $this->assertSame($policy->withRenderLocale($locale)->fingerprint(), $data['body']['policy']);
            $this->assertSame($fingerprint, $policy->fingerprint());
            $this->assertSame(Locale::Slovak, $policy->renderLocale);
        }
    }

    public function test_native_accent_case_and_padding_collisions_are_ambiguous_not_first_match_or_alias_redirect(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            $this->markTestSkipped('Parent-owned MySQL/MariaDB utf8mb4_unicode_ci equality required; SQLite is not equivalent evidence.');
        }
        foreach (['Žena', 'zena', 'edge', 'edge '] as $index => $slug) {
            $this->book($slug, ['id' => $index + 1]);
        }
        foreach (['ZENA', 'edge'] as $slug) {
            $this->assertSame(2, DB::table('books')->where('slug', $slug)->count(), 'Fixture must exercise actual native comparison.');
            $query = $this->resolver([new ContentAlias(ContentKind::Book, 'catalog', 'alias-'.$slug, $slug)]);
            foreach ([$slug, 'alias-'.$slug] as $key) {
                $result = $query->detail($this->lookup(slug: $key));
                $this->assertSame(ResolutionStatus::Ambiguous, $result->status);
                $this->assertNull($result->content);
                $this->assertNull($result->redirect);
            }
        }
    }

    /** @param list<ContentAlias> $aliases */
    private function resolver(array $aliases = [], ?ContentPolicy $policy = null): PublicContentQuery
    {
        return new PublicContentQuery(DB::connection(), new TargetRegistry([
            new SectionBinding('catalog', ContentKind::Book, '/catalog', '1'),
            new SectionBinding('journal', ContentKind::Blog, '/journal', '2'),
            new SectionBinding('events', ContentKind::Event, '/events'),
            new SectionBinding('directory', ContentKind::Person, '/directory'),
            new SectionBinding('pages', ContentKind::Page, '/pages', pageKeys: ['visible']),
        ], $aliases), $policy ?? new ContentPolicy, new DateTimeImmutable('2026-01-01T12:00:00+00:00'));
    }

    private function lookup(ContentKind $kind = ContentKind::Book, string $slug = 'visible', ?CategorySelection $category = null): Lookup
    {
        return new Lookup($kind, match ($kind) {
            ContentKind::Book => 'catalog', ContentKind::Blog => 'journal', ContentKind::Event => 'events',
            ContentKind::Person => 'directory', ContentKind::Page => 'pages',
        }, $slug, Locale::English, ['', 'en'], $category ?? CategorySelection::unrestricted(), 7);
    }

    /** @param array<string, mixed> $overrides */
    private function book(string $slug, array $overrides = []): int
    {
        return DB::table('books')->insertGetId($overrides + ['title' => 'Synthetic', 'slug' => $slug, 'published' => true, 'published_at' => '2025-01-01 00:00:00', 'language' => 'en']);
    }

    private function seedKind(ContentKind $kind): void
    {
        $rich = '<p onclick="unsafe()">Synthetic retained<strong> meaning</strong></p><script>unsafe()</script><img src="https://attacker.invalid/tracker">';
        if ($kind === ContentKind::Page) {
            DB::table('pages')->insert(['id' => 101, 'page_key' => 'visible', 'name_sk' => 'Synthetic', 'name_en' => '', 'body_sk' => $rich, 'body_en' => null]);

            return;
        }
        $row = ['id' => 101, 'title' => '<img onerror="plainTextSentinel()">', 'slug' => 'visible', 'published' => true, 'language' => '', 'teaser' => '<p onclick="unsafe()">Synthetic retained<strong> meaning</strong></p><script>unsafe()</script>', 'body' => $rich, 'legacy_user_id' => 77];
        $row += match ($kind) {
            ContentKind::Book => ['published_at' => '2025-01-01 00:00:00', 'sample' => '', 'links' => ' '],
            ContentKind::Blog => ['blog_type_id' => 2, 'publish_at' => '2025-01-01 00:00:00'],
            ContentKind::Event => ['time_start' => '12:34:56'],
            ContentKind::Person => ['type_id' => 7],
        };
        DB::table($kind->value)->insert($row);
    }
}
