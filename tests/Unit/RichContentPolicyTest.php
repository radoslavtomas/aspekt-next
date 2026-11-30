<?php

namespace Tests\Unit;

use App\Enums\Locale;
use App\Support\LegacyImport\Registry;
use App\Support\Media\MediaResolution;
use App\Support\Media\MediaResolver;
use App\Support\Media\MediaStatus;
use App\Support\Media\StoragePath;
use App\Support\Media\VerifiedMedia;
use App\Support\PublicContent\UrlPolicy;
use App\Support\RichContent\ContentPolicy;
use App\Support\RichContent\RichContentRejected;
use App\Support\RichContent\RichContentService;
use Dom\HTMLDocument;
use PHPUnit\Framework\TestCase;

final class RichContentPolicyTest extends TestCase
{
    public function test_every_registered_field_is_supported_and_null_empty_and_blank_remain_distinct(): void
    {
        $service = new RichContentService;
        $policy = new ContentPolicy;
        foreach (Registry::tables() as $table) {
            foreach (Registry::richFields($table) as $column) {
                $this->assertNull($service->transform($table, $column, null, $policy)->canonical);
                $this->assertSame('', $service->transform($table, $column, '', $policy)->canonical->toHtml());
                $this->assertSame(' ', $service->transform($table, $column, ' ', $policy)->canonical->toHtml());
                $result = $service->transform($table, $column, '<p>Žena <strong>text</strong></p>', $policy);
                $this->assertSame('<p>Žena <strong>text</strong></p>', $result->rendered->toHtml());
            }
        }
        $this->expectException(RichContentRejected::class);
        $service->transform('orders', 'comment', '<p>Not registered</p>', $policy);
    }

    public function test_hostile_markup_is_structurally_removed_with_bounded_codes_and_safe_text_retained(): void
    {
        $html = '<script>alert(1)</script><p onclick="evil()" style="position:fixed;background:url(https://evil.invalid)">Safe <a href="jav&#x61;script:evil()">text</a><svg><a onload="evil()">bad</a></svg></p>';
        $result = (new RichContentService)->transform('books', 'body', $html, new ContentPolicy);
        $this->assertSame('<p>Safe <a>text</a></p>', $result->canonical->toHtml());
        $this->assertContains('unsafe_url', array_column($result->issues, 'code'));
        $this->assertNotEmpty($result->issues);
        foreach ($result->issues as $issue) {
            $this->assertMatchesRegularExpression('/^[a-z_]+$/D', $issue->code);
            $this->assertGreaterThan(0, $issue->count);
        }
    }

    public function test_legacy_structure_and_safe_style_tokens_are_idempotent_and_embeds_are_inert(): void
    {
        $html = '<h2 id="chapter">Title</h2><a href="#chapter">Jump</a><div class="grid-layout" style="--cols: repeat(2, 1fr)"><div class="grid-layout-col" style="--col-span:span 1"><p style="text-align:center;color:#a220e8">Text</p></div></div><details open><summary>More</summary><table><tr><th scope="col">Head</th><td colspan="2">Value</td></tr></table></details><ul data-type="taskList"><li data-type="taskItem" data-checked="true"><label><input type="checkbox" checked></label><div><p>Task</p></div></li></ul><div data-youtube-video><iframe src="https://www.youtube.com/embed/abcdefghijk"></iframe></div>';
        $service = new RichContentService;
        $policy = new ContentPolicy;
        $result = $service->transform('pages', 'body_sk', $html, $policy);
        $canonical = $result->canonical->toHtml();
        $this->assertSame($canonical, $service->transform('pages', 'body_sk', $canonical, $policy)->canonical->toHtml());
        foreach (['<h2 id="rc-', 'href="#rc-', 'data-rc-grid="2"', '<details open', '<table>', '<th scope="col">', 'data-checked="true"', 'data-rc-embed="youtube"', 'rc-align-center', 'rc-color-a220e8'] as $part) {
            $this->assertStringContainsString($part, $canonical);
        }
        foreach (['iframe', '<input', 'src='] as $part) {
            $this->assertStringNotContainsString($part, $result->rendered->toHtml());
        }
        $this->assertStringNotContainsString('style=', $canonical);
        $this->assertCount(1, $result->embeds);
    }

    public function test_unknown_safe_elements_are_review_visible_not_silently_discarded(): void
    {
        $result = (new RichContentService)->transform('books', 'body', '<article><p>Keep me</p></article>', new ContentPolicy);
        $this->assertSame('<p>Keep me</p>', $result->canonical->toHtml());
        $this->assertContains('unsupported_element', array_column($result->issues, 'code'));
    }

    public function test_compact_profiles_fail_explicitly_for_structures_they_cannot_represent(): void
    {
        $this->expectException(RichContentRejected::class);
        $this->expectExceptionMessage('profile_structure');
        (new RichContentService)->transform('translations', 'en', '<table><tr><td>Keep</td></tr></table>', new ContentPolicy);
    }

    public function test_all_limits_and_encoding_fail_without_truncation(): void
    {
        $cases = [
            [new ContentPolicy(maxBytes: 64), str_repeat('a', 65), 'byte_limit'],
            [new ContentPolicy, "\xC3\x28", 'invalid_utf8'],
            [new ContentPolicy(maxNodes: 4), '<p>a<b>b</b>c</p>', 'node_limit'],
            [new ContentPolicy(maxDepth: 3), '<div><div><div><p>deep</p></div></div></div>', 'depth_limit'],
        ];
        foreach ($cases as [$policy, $html, $code]) {
            try {
                (new RichContentService)->transform('books', 'body', $html, $policy);
                $this->fail('Expected explicit rejection.');
            } catch (RichContentRejected $failure) {
                $this->assertSame($code, $failure->reason);
                $this->assertStringNotContainsString($html, $failure->getMessage());
            }
        }
    }

    public function test_url_contexts_reject_ambiguous_authorities_without_rewriting_http_editorial_links(): void
    {
        $policy = new UrlPolicy;
        foreach (['javascript:alert(1)', '//evil.invalid/x', '\\evil.invalid', 'https://user:pass@example.invalid/', 'https://example.invalid:bad/', "https://example.invalid/\n", '%252f%252fevil.invalid', '/%2e%2e/private', 'https://example.invalid\\@evil.invalid'] as $url) {
            $this->assertNull($policy->link($url)->url, $url);
        }
        foreach (['http://example.invalid/a?b=c&d=e', 'mailto:editor@example.invalid', 'tel:+421123456', '#chapter', '/books/title', 'books/title'] as $url) {
            $this->assertSame($url, $policy->link($url)->url);
        }
        $this->assertNull($policy->internalRoute('https://example.invalid/')->url);
        $this->assertSame('/books/title', $policy->internalRoute('/books/title')->url);
        $this->assertNull($policy->embed('https://www.youtube.com.evil.invalid/embed/abcdefghijk'));
        $this->assertNull($policy->embed('http://www.youtube.com/embed/abcdefghijk'));
        $this->assertNull($policy->embed('https://www.youtube.com/embed/abcdefghijk?autoplay=1'));
    }

    public function test_storage_reference_normalization_is_contextual_and_evidence_keeps_duplicate_identities(): void
    {
        foreach (['covers/Žena.jpg', '/covers/Žena.jpg', '/storage/covers/Žena.jpg'] as $path) {
            $this->assertSame('covers/Žena.jpg', StoragePath::normalize($path));
        }
        foreach (['../private.jpg', '/storage/%252e%252e/private.jpg', '/storage/a%2fb.jpg', '//evil.invalid/a.jpg', 'https://example.invalid/storage/a.jpg', '/private/a.jpg', 'a.php.jpg', 'a.svg'] as $path) {
            $this->assertNull(StoragePath::normalize($path), $path);
        }
        $first = new VerifiedMedia('files:1', 'covers/Žena.jpg', 'image', 'image/jpeg', 'jpg', '123', 20, 30, 'Supplied alternative');
        $second = new VerifiedMedia('downloads:1', 'covers/Žena.jpg', 'image', 'image/jpeg', 'jpg', '123', 20, 30);
        $policy = new ContentPolicy(verifiedMedia: [$first, $second]);
        $resolved = (new MediaResolver($policy))->resolveBatch([
            ['reference' => '/storage/covers/Žena.jpg', 'purpose' => 'image', 'identity' => 'files:1'],
            ['reference' => '/storage/covers/Žena.jpg', 'purpose' => 'image', 'identity' => 'downloads:1'],
            ['reference' => 'missing.jpg', 'purpose' => 'image', 'identity' => null],
            ['reference' => 'covers/Žena.jpg', 'purpose' => 'image', 'identity' => 'files:999'],
        ]);
        $this->assertCount(4, $resolved);
        $this->assertSame(MediaStatus::VerifiedPublic, $resolved[0]->status);
        $this->assertSame('/storage/covers/%C5%BDena.jpg', $resolved[0]->url);
        $this->assertSame(MediaStatus::VerifiedPublic, $resolved[1]->status);
        $this->assertSame(MediaStatus::Unverified, $resolved[2]->status);
        $this->assertSame(MediaStatus::Unverified, $resolved[3]->status);
        $this->assertNotSame($resolved[0]->media->identity, $resolved[1]->media->identity);
    }

    public function test_unverified_images_never_load_and_forged_attachment_id_cannot_use_a_valid_path(): void
    {
        $asset = new VerifiedMedia('files:1', 'cover.jpg', 'image', 'image/jpeg', 'jpg', '20', 10, 20);
        $policy = new ContentPolicy(verifiedMedia: [$asset]);
        $service = new RichContentService;
        $result = $service->transform('books', 'body', '<img src="/storage/cover.jpg" data-id="999" alt="Supplied"><img src="missing.jpg" alt=""><img src="https://remote.invalid/a.jpg" alt="Remote">', $policy);
        $this->assertStringNotContainsString('src=', $result->rendered->toHtml());
        $this->assertContains('media_unverified', array_column($result->issues, 'code'));
        $this->assertContains('media_unsafe', array_column($result->issues, 'code'));
        $trusted = $service->transform('books', 'body', '<img src="/storage/cover.jpg" data-id="1" alt="Supplied">', $policy);
        $this->assertStringContainsString('src="/storage/cover.jpg"', $trusted->rendered->toHtml());
        $this->assertStringContainsString('alt="Supplied"', $trusted->rendered->toHtml());
    }

    public function test_fingerprint_binds_every_output_policy_input_and_fits_manifest_limit(): void
    {
        $policy = new ContentPolicy;
        $this->assertLessThanOrEqual(100, strlen($policy->fingerprint()));
        $this->assertSame($policy->fingerprint(), (new ContentPolicy)->fingerprint());
        $this->assertNotSame($policy->fingerprint(), (new ContentPolicy(maxDepth: 31))->fingerprint());
        $this->assertNotSame($policy->fingerprint(), (new ContentPolicy(storageOrigins: ['https://old.example.invalid']))->fingerprint());
        $this->assertNotSame($policy->fingerprint(), (new ContentPolicy(verifiedMedia: [new VerifiedMedia('files:1', 'cover.jpg', 'image', 'image/jpeg', 'jpg', '20')]))->fingerprint());
    }

    public function test_both_actual_legacy_grid_families_checked_lists_and_details_content_survive(): void
    {
        $service = new RichContentService;
        $policy = new ContentPolicy;
        $cases = [
            ['<div class="grid-layout" data-cols="3" data-from-breakpoint="lg" style="--cols:repeat(3,minmax(0, 1fr))"><div class="grid-layout-col" data-col-span="2" style="--col-span:span 2 / span 2"><p>A</p></div></div>', ['data-rc-grid="3"', 'data-rc-span="2"', 'data-rc-stack="lg"']],
            ['<div class="filament-tiptap-grid" type="asymetric-left-thirds"><div class="filament-tiptap-grid__column"><p>A</p></div><div class="filament-tiptap-grid__column"><p>B</p></div></div>', ['data-rc-grid="2"', 'data-rc-layout="asymetric-left-thirds"']],
            ['<div class="filament-tiptap-grid-builder" data-cols="4" data-stack-at="md" style="grid-template-columns:repeat(4, 1fr)"><div class="filament-tiptap-grid-builder__column" data-col-span="2"><p>A</p></div></div>', ['data-rc-grid="4"', 'data-rc-span="2"', 'data-rc-stack="md"']],
            ['<ul class="checked-list"><li><p>Done</p></li></ul>', ['data-type="taskList"', 'data-checked="true"', 'Done']],
            ['<details><summary>More</summary><div data-type="detailsContent"><p>Text</p></div></details>', ['data-type="detailsContent"', 'Text']],
        ];
        foreach ($cases as [$html, $expected]) {
            $result = $service->transform('books', 'body', $html, $policy);
            foreach ($expected as $part) {
                $this->assertStringContainsString($part, $result->canonical->toHtml());
            }
            $this->assertSame($result->canonical->toHtml(), $service->transform('books', 'body', $result->canonical->toHtml(), $policy)->canonical->toHtml());
        }
    }

    public function test_mutation_xss_reparsing_cannot_recreate_executable_or_remote_nodes(): void
    {
        $payloads = [
            '<math><mtext><table><mglyph><style><!--</style><img title="--><img src=https://evil.invalid/x onerror=alert(1)>">',
            '<svg></p><style><g title="</style><img src=x onerror=alert(1)>">',
            '<noscript><p title="</noscript><img src=x onerror=alert(1)>">',
            '<table><a href="javascript:alert(1)"><tr><td><p onfocus="alert(1)" tabindex="0">Safe</p></table>',
            '<div data-rc-embed="youtube" data-rc-id="bad"><img src="https://evil.invalid/a.jpg"></div>',
            '<p><img src="cover.jpg" data-id="forged"></p>',
        ];
        $service = new RichContentService;
        foreach ($payloads as $payload) {
            $result = $service->transform('books', 'body', $payload, new ContentPolicy);
            $html = $result->rendered->toHtml();
            $document = HTMLDocument::createFromString('<!doctype html><html><body>'.$html.'</body></html>', 0, 'UTF-8');
            foreach ($document->getElementsByTagName('*') as $element) {
                $this->assertNotContains($element->localName, ['script', 'iframe', 'svg', 'math', 'style', 'object', 'embed', 'input']);
                foreach ($element->attributes as $attribute) {
                    $this->assertFalse(str_starts_with($attribute->name, 'on'));
                    $this->assertNotContains($attribute->name, ['src', 'srcset', 'srcdoc']);
                }
            }
            $this->assertSame($result->canonical->toHtml(), $service->transform('books', 'body', $result->canonical->toHtml(), new ContentPolicy)->canonical->toHtml());
        }
    }

    public function test_download_links_require_purpose_matched_evidence_and_preserve_inert_canonical_intent(): void
    {
        $service = new RichContentService;
        $policy = new ContentPolicy(verifiedMedia: [new VerifiedMedia('files:1', 'document.pdf', 'download', 'application/pdf', 'pdf', '123')]);
        $html = '<p><a href="/storage/document.pdf" data-id="999">Forged</a><a href="/storage/missing.pdf">Missing</a><a href="/storage/document.pdf" data-id="1">Verified</a></p>';
        $result = $service->transform('books', 'links', $html, $policy);
        $this->assertCount(3, $result->assets);
        $this->assertStringNotContainsString('href=', $result->canonical->toHtml());
        $this->assertSame(1, substr_count($result->rendered->toHtml(), 'href='));
        $this->assertStringContainsString('href="/storage/document.pdf">Verified</a>', $result->rendered->toHtml());
        $this->assertSame($result->canonical->toHtml(), $service->transform('books', 'links', $result->canonical->toHtml(), $policy)->canonical->toHtml());
        $this->assertStringContainsString('Forged', $result->rendered->toHtml());
        $this->assertStringContainsString('Missing', $result->rendered->toHtml());
    }

    public function test_render_regenerates_bounded_formatting_but_never_source_css(): void
    {
        $result = (new RichContentService)->transform('books', 'body', '<p style="color:#a220e8;text-align:center;position:fixed;z-index:9999;background:url(https://evil.invalid)">Text</p>', new ContentPolicy);
        $this->assertStringNotContainsString('style=', $result->canonical->toHtml());
        $this->assertStringContainsString('color:#a220e8', $result->rendered->toHtml());
        $this->assertStringContainsString('text-align:center', $result->rendered->toHtml());
        $this->assertStringNotContainsString('position', $result->rendered->toHtml());
        $this->assertStringNotContainsString('url(', $result->rendered->toHtml());
    }

    public function test_safe_space_filenames_are_encoded_contextually_and_origin_aliases_are_exact(): void
    {
        foreach (['covers/Žena kniha.jpg', '/storage/covers/%C5%BDena%20kniha.jpg'] as $reference) {
            $this->assertSame('covers/Žena kniha.jpg', StoragePath::normalize($reference));
        }
        $origins = ['https://old.example.invalid'];
        $this->assertSame('covers/Žena kniha.jpg', StoragePath::normalize('https://old.example.invalid/storage/covers/%C5%BDena%20kniha.jpg', $origins));
        foreach (['https://old.example.invalid.evil.invalid/storage/a.jpg', 'https://old.example.invalid@evil.invalid/storage/a.jpg', 'https://old.example.invalid:443/storage/a.jpg', 'https://old.example.invalid/storage/a%2520b.jpg'] as $reference) {
            $this->assertNull(StoragePath::normalize($reference, $origins));
        }
        $asset = new VerifiedMedia('files:1', 'covers/Žena kniha.jpg', 'image', 'image/jpeg', 'jpg', '20');
        $result = (new RichContentService)->transform('books', 'body', '<img src="/storage/covers/%C5%BDena%20kniha.jpg" data-id="1" alt="Supplied">', new ContentPolicy(verifiedMedia: [$asset]));
        $this->assertStringContainsString('src="/storage/covers/%C5%BDena%20kniha.jpg"', $result->rendered->toHtml());
    }

    public function test_attribute_table_grid_bounds_and_encoding_controls_are_explicit(): void
    {
        $cases = [
            [new ContentPolicy(maxAttributes: 1), '<p title="x" class="y">Text</p>', 'attribute_limit'],
            [new ContentPolicy, '<p title="'.str_repeat('x', 4097).'">Text</p>', 'attribute_size_limit'],
            [new ContentPolicy(maxTableCells: 1), '<table><tr><td>A</td><td>B</td></tr></table>', 'table_limit'],
            [new ContentPolicy(maxGridColumns: 2), '<div data-rc-grid="3"><p>Text</p></div>', 'grid_limit'],
            [new ContentPolicy, '<table><tr><td colspan="101">Text</td></tr></table>', 'table_or_list_value_limit'],
            [new ContentPolicy, "<p>Text\0</p>", 'invalid_control'],
        ];
        foreach ($cases as [$policy, $html, $code]) {
            try {
                (new RichContentService)->transform('books', 'body', $html, $policy);
                $this->fail('Expected explicit bound rejection.');
            } catch (RichContentRejected $failure) {
                $this->assertSame($code, $failure->reason);
            }
        }
    }

    public function test_spoofed_embed_metadata_never_discards_unrelated_safe_text(): void
    {
        $html = '<div data-rc-embed="youtube" data-rc-id="abcdefghijk"><p>Important safe meaning</p></div>';
        $result = (new RichContentService)->transform('books', 'body', $html, new ContentPolicy);
        $this->assertStringContainsString('Important safe meaning', $result->canonical->toHtml());
        $this->assertContains('invalid_embed', array_column($result->issues, 'code'));
        $this->assertCount(0, $result->embeds);
    }

    public function test_unsupported_classes_and_image_handlers_are_review_visible_without_leaking_values(): void
    {
        $result = (new RichContentService)->transform('books', 'body', '<p class="overlay-secret" style="position:fixed">Text</p><img src="missing.jpg" onerror="sensitive()" alt="Supplied">', new ContentPolicy);
        $this->assertContains('class_removed', array_column($result->issues, 'code'));
        $this->assertContains('attribute_removed', array_column($result->issues, 'code'));
        $this->assertContains('style_normalized', array_column($result->issues, 'code'));
        $issues = json_encode($result->issues, JSON_THROW_ON_ERROR);
        foreach (['secret', 'sensitive', 'missing.jpg', 'position'] as $private) {
            $this->assertStringNotContainsString($private, $issues);
        }
    }

    public function test_media_statuses_purposes_mime_and_public_value_omissions_are_explicit(): void
    {
        $policy = new ContentPolicy(missingKeys: ['missing.jpg']);
        $results = (new MediaResolver($policy))->resolveBatch([
            ['reference' => 'missing.jpg', 'purpose' => 'image', 'identity' => null],
            ['reference' => 'safe.jpg', 'purpose' => 'unknown', 'identity' => null],
            ['reference' => 'unsafe.svg', 'purpose' => 'image', 'identity' => null],
        ]);
        $this->assertSame(MediaStatus::Missing, $results[0]->status);
        $this->assertSame(MediaStatus::Unsupported, $results[1]->status);
        $this->assertSame(MediaStatus::Unsafe, $results[2]->status);
        foreach ($results as $result) {
            $this->assertNull($result->publicValue());
        }
        $evidence = new VerifiedMedia('files:1', 'safe.jpg', 'image', 'image/jpeg', 'jpg', '9007199254740993');
        $resolved = (new MediaResolver(new ContentPolicy(verifiedMedia: [$evidence])))->resolveBatch([
            ['reference' => 'safe.jpg', 'purpose' => 'download', 'identity' => 'files:1'],
            ['reference' => 'safe.jpg', 'purpose' => 'image', 'identity' => 'files:1'],
        ]);
        $this->assertNull($resolved[0]->url);
        $public = $resolved[1]->publicValue();
        $this->assertSame('9007199254740993', $public['bytes']);
        $this->assertNull($public['alt']);
        foreach (['identity', 'key', 'disk', 'path', 'signedUrl'] as $private) {
            $this->assertArrayNotHasKey($private, $public);
        }
        $this->expectException(\InvalidArgumentException::class);
        new VerifiedMedia('files:2', 'unsafe.jpg', 'image', 'text/html', 'jpg', '20');
    }

    public function test_task_state_is_accessible_text_in_explicit_ui_locale_and_never_persisted_as_editor_content(): void
    {
        $service = new RichContentService;
        $html = '<ul data-type="taskList"><li data-type="taskItem" data-checked="true"><p>First</p></li><li data-type="taskItem" data-checked="false"><p>Second</p></li></ul>';
        $sk = $service->transform('books', 'body', $html, new ContentPolicy(renderLocale: Locale::Slovak));
        $en = $service->transform('books', 'body', $html, new ContentPolicy(renderLocale: Locale::English));
        $this->assertSame($sk->canonical->toHtml(), $en->canonical->toHtml());
        $this->assertStringNotContainsString('rc-task-state', $sk->canonical->toHtml());
        $this->assertStringContainsString('Dokončená úloha: ', $sk->rendered->toHtml());
        $this->assertStringContainsString('Nedokončená úloha: ', $sk->rendered->toHtml());
        $this->assertStringContainsString('Completed task: ', $en->rendered->toHtml());
        $this->assertStringContainsString('Incomplete task: ', $en->rendered->toHtml());
        $this->assertStringNotContainsString('<input', $en->rendered->toHtml());
        $this->assertNotSame($sk->fingerprint, $en->fingerprint);
    }

    public function test_storage_like_anchor_variants_cannot_escape_the_evidence_boundary(): void
    {
        $service = new RichContentService;
        $policy = new ContentPolicy(storageOrigins: ['https://old.example.invalid']);
        foreach (['/%73torage/document.pdf', 'storage/document.pdf', '%73torage/document.pdf', '/%2573torage/document.pdf',
            '/storage%2Fdocument.pdf', '/%73torage%2fdocument.pdf', 'https://OLD.EXAMPLE.INVALID/storage/document.pdf',
            'https://old.example.invalid/%73torage/document.pdf', 'https://old.example.invalid:443/storage/document.pdf'] as $reference) {
            $result = $service->transform('books', 'links', '<a href="'.$reference.'">Download</a>', $policy);
            $this->assertStringNotContainsString('href=', $result->canonical->toHtml(), $reference);
            $this->assertStringNotContainsString('href=', $result->rendered->toHtml(), $reference);
            $this->assertStringContainsString('Download', $result->rendered->toHtml());
            $this->assertNotEmpty($result->issues);
            $this->assertTrue(StoragePath::isReference($reference, $policy->storageOrigins));
            $this->assertNull((new UrlPolicy)->publicLink($reference, $policy->storageOrigins)->url);
        }
        $this->assertStringContainsString('href="https://editorial.invalid/storage/document.pdf"',
            $service->transform('books', 'links', '<a href="https://editorial.invalid/storage/document.pdf">Editorial link</a>', $policy)->rendered->toHtml());
    }

    public function test_canonical_looking_anchor_collision_allocates_unique_ids_without_retargeting_or_churn(): void
    {
        $service = new RichContentService;
        $policy = new ContentPolicy;
        $html = '<h2 id="chapter">First</h2><h2 id="rc-667b9327cc0b3ab6">Second</h2><a href="#chapter">Jump</a><a href="#rc-667b9327cc0b3ab6">Second jump</a><h2 id="chapter">Duplicate source ID</h2>';
        $result = $service->transform('books', 'body', $html, $policy);
        $document = HTMLDocument::createFromString('<!doctype html><html><body>'.$result->canonical->toHtml().'</body></html>', 0, 'UTF-8');
        $headings = $document->getElementsByTagName('h2');
        $links = $document->getElementsByTagName('a');
        $first = $headings[0]->getAttribute('id');
        $second = $headings[1]->getAttribute('id');
        $this->assertNotSame($first, $second);
        $this->assertSame('#'.$first, $links[0]->getAttribute('href'));
        $this->assertSame('#'.$second, $links[1]->getAttribute('href'));
        $this->assertFalse($headings[2]->hasAttribute('id'));
        $this->assertContains('duplicate_anchor', array_column($result->issues, 'code'));
        $this->assertSame($result->canonical->toHtml(), $service->transform('books', 'body', $result->canonical->toHtml(), $policy)->canonical->toHtml());
    }

    public function test_private_evidence_policy_and_transformation_types_do_not_serialize_as_public_props(): void
    {
        $evidence = new VerifiedMedia('files:1', 'private-looking-safe.jpg', 'image', 'image/jpeg', 'jpg', '20');
        $policy = new ContentPolicy(verifiedMedia: [$evidence]);
        $resolution = (new MediaResolver($policy))->resolveBatch([['reference' => $evidence->key, 'purpose' => 'image', 'identity' => $evidence->identity]])[0];
        $result = (new RichContentService)->transform('books', 'body', '<img src="private-looking-safe.jpg" data-id="1" alt="Supplied">', $policy);
        foreach ([$evidence, $policy, $resolution, $result, $result->canonical, $result->rendered] as $private) {
            $this->assertSame('[]', json_encode($private, JSON_THROW_ON_ERROR));
        }
        $this->assertSame(['html', 'policy'], array_keys($result->rendered->publicValue()));
        $this->assertSame('/storage/private-looking-safe.jpg', $resolution->publicValue()['url']);
        foreach (['javascript:alert(1)', '/storage/different.jpg', 'https://private.invalid/file.jpg'] as $url) {
            try {
                new MediaResolution(MediaStatus::VerifiedPublic, $url, $evidence);
                $this->fail('Arbitrary public media URL accepted.');
            } catch (\InvalidArgumentException $failure) {
                $this->assertSame('invalid_public_media_resolution', $failure->getMessage());
            }
        }
    }

    public function test_unsupported_embed_fallback_retains_safe_children_and_is_canonical_stable(): void
    {
        $service = new RichContentService;
        $policy = new ContentPolicy;
        foreach ([
            '<div data-rc-embed="youtube" data-rc-id="abcdefghijk" src="https://example.invalid/video">KEEP IMPORTANT TEXT</div>',
            '<div data-rc-embed="youtube" data-rc-id="bad" src="https://example.invalid/video"><p>Safe <strong>meaning</strong></p><a href="/books/title">Existing link</a></div>',
            '<iframe src="https://example.invalid/video"></iframe>',
        ] as $html) {
            $result = $service->transform('books', 'body', $html, $policy);
            $canonical = $result->canonical->toHtml();
            if (str_contains($html, 'KEEP IMPORTANT TEXT')) {
                $this->assertStringContainsString('KEEP IMPORTANT TEXT', $canonical);
            }
            if (str_contains($html, 'Safe <strong>meaning</strong>')) {
                $this->assertStringContainsString('<p>Safe <strong>meaning</strong></p>', $canonical);
                $this->assertStringContainsString('Existing link', $canonical);
            }
            $this->assertStringContainsString('href="https://example.invalid/video"', $canonical);
            $this->assertSame($canonical, $service->transform('books', 'body', $canonical, $policy)->canonical->toHtml());
            $this->assertStringNotContainsString('<iframe', $result->rendered->toHtml());
        }
    }

    public function test_unsupported_storage_embed_fallback_uses_first_pass_batched_evidence_and_diagnostics(): void
    {
        $service = new RichContentService;
        $policy = new ContentPolicy;
        foreach (['/storage/document.pdf', '/%73torage/document.pdf', '/storage%2fdocument.pdf'] as $url) {
            $result = $service->transform('books', 'body', '<iframe src="'.$url.'"></iframe>', $policy);
            $this->assertCount(1, $result->assets);
            $this->assertStringNotContainsString('href=', $result->canonical->toHtml());
            $this->assertStringNotContainsString('href=', $result->rendered->toHtml());
            $this->assertContains($url === '/storage/document.pdf' ? 'media_unverified' : 'media_unsafe', array_column($result->issues, 'code'));
            $this->assertSame($result->canonical->toHtml(), $service->transform('books', 'body', $result->canonical->toHtml(), $policy)->canonical->toHtml());
        }
        $verified = new ContentPolicy(verifiedMedia: [new VerifiedMedia('downloads:1', 'document.pdf', 'download', 'application/pdf', 'pdf', '20')]);
        $result = $service->transform('books', 'body', '<iframe src="/storage/document.pdf"></iframe>', $verified);
        $this->assertStringNotContainsString('href=', $result->canonical->toHtml());
        $this->assertStringContainsString('href="/storage/document.pdf"', $result->rendered->toHtml());
    }

    public function test_fragment_target_lookup_decodes_percent_encoding_once_like_the_browser(): void
    {
        $service = new RichContentService;
        foreach ([['chapter', 'ch%61pter'], ['a&amp;b', 'a%26b'], ['ch%61pter', 'ch%2561pter']] as [$id, $fragment]) {
            $result = $service->transform('books', 'body', '<h2 id="'.$id.'">Target</h2><a href="#'.$fragment.'">Jump</a>', new ContentPolicy);
            $document = HTMLDocument::createFromString('<!doctype html><html><body>'.$result->canonical->toHtml().'</body></html>', 0, 'UTF-8');
            $this->assertSame('#'.$document->getElementsByTagName('h2')[0]->getAttribute('id'),
                $document->getElementsByTagName('a')[0]->getAttribute('href'));
            $this->assertSame($result->canonical->toHtml(), $service->transform('books', 'body', $result->canonical->toHtml(), new ContentPolicy)->canonical->toHtml());
        }
    }

    public function test_recognized_provider_embed_retains_supplied_fallback_text_outside_inert_descriptor(): void
    {
        $service = new RichContentService;
        $result = $service->transform('books', 'body', '<iframe src="https://www.youtube.com/embed/abcdefghijk">Important supplied fallback text</iframe>', new ContentPolicy);
        $this->assertStringContainsString('Important supplied fallback text', $result->canonical->toHtml());
        $this->assertCount(1, $result->embeds);
        $this->assertSame($result->canonical->toHtml(), $service->transform('books', 'body', $result->canonical->toHtml(), new ContentPolicy)->canonical->toHtml());
    }

    public function test_zero_byte_evidence_is_only_valid_for_an_explicit_empty_text_download(): void
    {
        $empty = new VerifiedMedia('downloads:1', 'empty.txt', 'download', 'text/plain', 'txt', '0');
        $resolved = (new MediaResolver(new ContentPolicy(verifiedMedia: [$empty])))->resolveBatch([
            ['reference' => 'empty.txt', 'purpose' => 'download', 'identity' => 'downloads:1'],
        ])[0];
        $this->assertSame('0', $resolved->publicValue()['bytes']);
        foreach ([
            ['empty.jpg', 'image', 'image/jpeg', 'jpg'],
            ['empty.pdf', 'download', 'application/pdf', 'pdf'],
            ['empty.mp3', 'audio', 'audio/mpeg', 'mp3'],
            ['empty.mp4', 'video', 'video/mp4', 'mp4'],
        ] as [$key, $purpose, $mime, $extension]) {
            try {
                new VerifiedMedia('files:1', $key, $purpose, $mime, $extension, '0');
                $this->fail('Zero-byte non-text asset accepted.');
            } catch (\InvalidArgumentException $failure) {
                $this->assertSame('invalid_media_evidence', $failure->getMessage());
            }
        }
    }

    public function test_formatting_keeps_last_allowed_value_per_property_before_sorting_canonical_tokens(): void
    {
        $service = new RichContentService;
        $cases = [
            ['<p style="color:#ffffff;color:#000000">Text</p>', ['rc-color-000000'], ['rc-color-ffffff'], ['color:#000000']],
            ['<p class="rc-color-ffffff rc-width-900 rc-align-right" style="color:#000000;width:20px;text-align:left">Text</p>',
                ['rc-color-000000', 'rc-width-20', 'rc-align-left'], ['rc-color-ffffff', 'rc-width-900', 'rc-align-right'], ['color:#000000', 'width:20px', 'text-align:left']],
            ['<p class="rc-bg-ffffff rc-bg-000000 rc-align-right rc-align-left" style="background-color:#a220e8;background-color:#000000;position:fixed">Text</p>',
                ['rc-bg-000000', 'rc-align-left'], ['rc-bg-ffffff', 'rc-bg-a220e8', 'rc-align-right'], ['background-color:#000000', 'text-align:left']],
        ];
        foreach ($cases as [$html, $kept, $removed, $declarations]) {
            $result = $service->transform('books', 'body', $html, new ContentPolicy);
            foreach ($kept as $token) {
                $this->assertStringContainsString($token, $result->canonical->toHtml());
            }
            foreach ($removed as $token) {
                $this->assertStringNotContainsString($token, $result->canonical->toHtml());
            }
            foreach ($declarations as $declaration) {
                $this->assertStringContainsString($declaration, $result->rendered->toHtml());
            }
            $this->assertSame($result->canonical->toHtml(), $service->transform('books', 'body', $result->canonical->toHtml(), new ContentPolicy)->canonical->toHtml());
        }
    }

    public function test_immutable_policy_indexes_and_cached_fingerprint_are_reused_with_explicit_locale_copy(): void
    {
        $asset = new VerifiedMedia('files:1', 'same.jpg', 'image', 'image/jpeg', 'jpg', '20');
        $duplicate = new VerifiedMedia('downloads:1', 'same.jpg', 'image', 'image/jpeg', 'jpg', '20');
        $policy = new ContentPolicy(verifiedMedia: [$asset, $duplicate], missingKeys: ['missing.jpg']);
        $this->assertSame($policy, $policy->withRenderLocale(Locale::Slovak));
        $english = $policy->withRenderLocale(Locale::English);
        $this->assertNotSame($policy, $english);
        $this->assertSame($english, $english->withRenderLocale(Locale::English));
        $this->assertSame($policy->verifiedMedia, $english->verifiedMedia);
        $this->assertSame($policy->missingKeys, $english->missingKeys);
        $this->assertNotSame($policy->fingerprint(), $english->fingerprint());
        $this->assertSame($policy->fingerprint(), (new \ReflectionProperty(ContentPolicy::class, 'cachedFingerprint'))->getValue($policy));
        $this->assertSame($asset, $policy->verifiedReference('same.jpg', 'image', 'files:1'));
        $this->assertNull($policy->verifiedReference('same.jpg', 'image', null));
        $this->assertNull($policy->verifiedReference('same.jpg', 'download', 'files:1'));
        $this->assertTrue($policy->isMissing('missing.jpg'));
        $this->assertFalse($policy->isMissing('same.jpg'));
        $this->assertSame([], (new MediaResolver($policy))->resolveBatch([]));
        $this->assertSame('[]', json_encode($english, JSON_THROW_ON_ERROR));
    }

    public function test_policy_rejects_contradictory_media_evidence_with_indexed_keys(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('contradictory_media_evidence');
        new ContentPolicy(verifiedMedia: [new VerifiedMedia('files:1', 'same.jpg', 'image', 'image/jpeg', 'jpg', '20')], missingKeys: ['same.jpg']);
    }

    public function test_preformatted_text_is_stable_across_every_server_and_browser_parse_boundary(): void
    {
        $service = new RichContentService;
        $policy = new ContentPolicy;
        $cases = [
            '<pre>synthetic code</pre>',
            "<pre>\nsynthetic code</pre>",
            "<pre>\n\nsynthetic code</pre>",
            '<pre>'.str_repeat("\n", 10).'synthetic code</pre>',
            "<pre>\r\n\r\nsynthetic code\r\n</pre>",
            '<pre><code>'.str_repeat("\n", 10).'synthetic code</code></pre>',
            '<pre><!-- source comment -->'.str_repeat("\n", 10).'synthetic code</pre>',
        ];
        foreach ($cases as $source) {
            $original = HTMLDocument::createFromString('<!doctype html><html><body>'.$source.'</body></html>', 0, 'UTF-8');
            $expected = $original->getElementsByTagName('pre')[0]->textContent;
            $canonical = null;
            $rendered = null;
            for ($pass = 0; $pass < 4; $pass++) {
                $result = $service->transform('books', 'body', $canonical ?? $source, $policy);
                foreach ([$result->canonical->toHtml(), $result->rendered->toHtml()] as $html) {
                    $reparsed = HTMLDocument::createFromString('<!doctype html><html><body>'.$html.'</body></html>', 0, 'UTF-8');
                    $this->assertSame($expected, $reparsed->getElementsByTagName('pre')[0]->textContent, 'PRE text changed after HTML5 reparse.');
                }
                if ($canonical !== null) {
                    $this->assertSame($canonical, $result->canonical->toHtml());
                    $this->assertSame($rendered, $result->rendered->toHtml());
                }
                $canonical = $result->canonical->toHtml();
                $rendered = $result->rendered->toHtml();
            }
        }
    }

    public function test_native_empty_and_top_fragments_remain_top_unless_an_exact_target_exists(): void
    {
        $service = new RichContentService;
        foreach (['#', '#top', '#TOP', '#%74op'] as $fragment) {
            $result = $service->transform('books', 'body', '<a href="'.$fragment.'">Top</a>', new ContentPolicy);
            $document = HTMLDocument::createFromString('<!doctype html><html><body>'.$result->canonical->toHtml().'</body></html>', 0, 'UTF-8');
            $this->assertSame($fragment, $document->getElementsByTagName('a')[0]->getAttribute('href'));
            $this->assertSame($result->canonical->toHtml(), $service->transform('books', 'body', $result->canonical->toHtml(), new ContentPolicy)->canonical->toHtml());
        }
        $result = $service->transform('books', 'body', '<h2 id="top">Actual target</h2><a href="#top">Target</a>', new ContentPolicy);
        $document = HTMLDocument::createFromString('<!doctype html><html><body>'.$result->canonical->toHtml().'</body></html>', 0, 'UTF-8');
        $this->assertSame('#'.$document->getElementsByTagName('h2')[0]->getAttribute('id'), $document->getElementsByTagName('a')[0]->getAttribute('href'));
    }
}
