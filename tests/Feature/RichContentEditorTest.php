<?php

namespace Tests\Feature;

use App\Filament\RichContent\CanonicalRichEditor;
use App\Filament\RichContent\EditorContent;
use App\Filament\RichContent\EditorDocument;
use App\Filament\RichContent\VerifiedAttachmentProvider;
use App\Support\Media\VerifiedMedia;
use App\Support\RichContent\ContentPolicy;
use App\Support\RichContent\RichContentRejected;
use App\Support\RichContent\RichContentService;
use Dom\HTMLDocument;
use Livewire\Livewire;
use Tests\Support\RichContentEditorHarness;
use Tests\TestCase;

class RichContentEditorTest extends TestCase
{
    private function boundary(?ContentPolicy $policy = null): EditorContent
    {
        return new EditorContent('pages', 'body_sk', $policy ?? new ContentPolicy);
    }

    public function test_persisted_hostile_html_is_sanitized_before_editor_hydration(): void
    {
        $boundary = $this->boundary();
        $state = $boundary->hydrate('<p onclick="alert(1)">Synthetic <strong>text</strong></p><script>alert(2)</script><img src="https://outside.invalid/a.png">');
        $json = json_encode($state, JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('onclick', $json);
        $this->assertStringNotContainsString('alert', $json);
        $this->assertStringNotContainsString('outside.invalid', $json);
        $this->assertStringContainsString('Synthetic', $json);
        $this->assertStringContainsString('<strong>text</strong>', $boundary->persist($state));
    }

    public function test_repeated_php_editor_round_trips_preserve_canonical_grammar(): void
    {
        $fixture = '<div data-rc-grid="3" data-rc-layout="responsive" data-rc-stack="md"><div data-rc-span="2"><p class="rc-align-center rc-color-a220e8">Grid <strong>one</strong></p></div><div data-rc-span="1"><p>Two</p></div></div>'
            .'<table><caption>Title</caption><thead><tr><th scope="col">Head</th></tr></thead><tbody><tr><td colspan="2">Cell</td></tr></tbody></table>'
            .'<details open><summary>Disclosure</summary><div data-type="detailsContent"><p>Hidden text</p></div></details>'
            .'<ul data-type="taskList"><li data-type="taskItem" data-checked="true"><p>Done</p></li><li data-type="taskItem" data-checked="false"><p>Pending</p></li></ul>'
            .'<p><span class="rc-bg-eeeeee rc-small">Formatting</span><img alt="Synthetic image" data-rc-media="fixtures/image.png" data-rc-identity="files:7"><a data-rc-media="fixtures/file.pdf" data-rc-identity="downloads:8">Attachment</a></p>'
            .'<div data-rc-embed="youtube" data-rc-id="abcdefghijk"><a href="https://www.youtube.com/watch?v=abcdefghijk">Video on YouTube</a></div>';
        $canonical = (new RichContentService)->transform('pages', 'body_sk', $fixture, new ContentPolicy)->canonical->toHtml();
        $boundary = $this->boundary();
        for ($i = 0; $i < 3; $i++) {
            $canonical = $boundary->persist($boundary->hydrate($canonical));
        }
        foreach (['data-rc-grid="3"', 'data-rc-span="2"', 'data-rc-stack="md"', '<caption>Title</caption>', 'scope="col"', 'colspan="2"', '<details open', 'data-type="detailsContent"', 'data-checked="true"', 'data-checked="false"', 'rc-color-a220e8', 'rc-bg-eeeeee', 'data-rc-media="fixtures/image.png"', 'data-rc-identity="downloads:8"', 'data-rc-embed="youtube"'] as $expected) {
            $this->assertStringContainsString($expected, $canonical);
        }
        $this->assertStringNotContainsString('src=', $canonical);
        $this->assertStringNotContainsString('style=', $canonical);
    }

    public function test_untrusted_editor_json_cannot_invoke_custom_nodes_or_raw_rendering(): void
    {
        $state = ['type' => 'doc', 'content' => [
            ['type' => 'paragraph', 'attrs' => ['onclick' => 'alert(1)', 'style' => 'position:fixed'], 'content' => [
                ['type' => 'text', 'text' => '<script>alert(1)</script>', 'marks' => [['type' => 'link', 'attrs' => ['href' => 'javascript:alert(2)']]]],
            ]],
            ['type' => 'renderedCustomBlock', 'html' => '<script>alert(3)</script>', 'attrs' => ['preview' => 'hostile']],
        ]];
        $this->expectException(RichContentRejected::class);
        $this->boundary()->hydrate($state);
    }

    public function test_projection_is_bounded_before_tiptap_and_null_empty_remain_distinct(): void
    {
        $boundary = $this->boundary(new ContentPolicy(maxNodes: 5));
        $this->assertNull($boundary->persist(null));
        $this->assertSame('', $boundary->persist(''));
        $this->expectException(RichContentRejected::class);
        $boundary->hydrate(['type' => 'doc', 'content' => array_fill(0, 10, ['type' => 'paragraph'])]);
    }

    public function test_attachment_provider_requires_explicit_identity_permission_and_never_falls_back_to_paths(): void
    {
        $media = new VerifiedMedia('files:7', 'fixtures/image.png', 'image', 'image/png', 'png', '32');
        $provider = new VerifiedAttachmentProvider(new ContentPolicy(verifiedMedia: [$media]), ['files:7']);
        $this->assertSame('/storage/fixtures/image.png', $provider->getFileAttachmentUrl('files:7'));
        foreach (['7', 'files:8', 'fixtures/image.png', '/storage/fixtures/image.png', '../image.png', ['id' => 'files:7']] as $forged) {
            $this->assertNull($provider->getFileAttachmentUrl($forged));
        }
        $this->assertNull((new VerifiedAttachmentProvider(new ContentPolicy(verifiedMedia: [$media]), []))->getFileAttachmentUrl('files:7'));
    }

    public function test_actual_filament_field_sanitizes_hydration_updates_save_and_reopen(): void
    {
        $this->withoutVite();
        $component = Livewire::test(RichContentEditorHarness::class, [
            'fixture' => '<p onclick="alert(1)">Initial safe</p><script>alert(2)</script>',
        ]);
        $this->assertStringNotContainsString('onclick', json_encode($component->get('data'), JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('alert', json_encode($component->get('data'), JSON_THROW_ON_ERROR));
        $component->set('data.body', ['type' => 'doc', 'content' => [
            ['type' => 'paragraph', 'attrs' => ['onclick' => 'alert(3)'], 'content' => [
                ['type' => 'text', 'text' => 'Edited safely', 'marks' => [['type' => 'bold']]],
            ]],
        ]])->call('save')->assertHasNoErrors();
        $this->assertSame('<p><strong>Edited safely</strong></p>', $component->get('saved'));
        $component->call('reopen')->call('save')->assertHasNoErrors();
        $this->assertSame('<p><strong>Edited safely</strong></p>', $component->get('saved'));
    }

    public function test_direct_upload_temporary_url_and_disk_fallbacks_are_disabled(): void
    {
        $field = CanonicalRichEditor::make('body')->forContent('pages', 'body_sk', new ContentPolicy);
        $field->fileAttachments(true);
        $this->assertFalse($field->hasFileAttachments());
        $this->assertNull($field->getFileAttachmentProvider());
        $this->assertNull($field->getFileAttachmentUrl('/storage/fixtures/image.png'));
        $this->assertNull($field->getUploadedFileAttachmentTemporaryUrl('forged'));
        $this->assertNull($field->saveUploadedFileAttachmentAndGetUrl());
    }

    public function test_atom_nodes_reject_unexpected_children_instead_of_losing_text(): void
    {
        foreach (['rcEmbed', 'rcImage', 'rcCol', 'hardBreak', 'horizontalRule', 'text'] as $type) {
            try {
                $this->boundary()->persist(['type' => 'doc', 'content' => [[
                    'type' => $type,
                    'text' => 'Synthetic',
                    'attrs' => ['data-rc-embed' => 'youtube', 'data-rc-id' => 'abcdefghijk'],
                    'content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'KEEP IMPORTANT JSON TEXT']]]],
                ]]]);
                $this->fail('Unexpected children must be explicitly rejected: '.$type);
            } catch (RichContentRejected $exception) {
                $this->assertSame('editor_atom_content', $exception->reason);
            }
        }
    }

    public function test_projection_rejects_objects_before_json_serializable_callbacks(): void
    {
        $payload = new class implements \JsonSerializable
        {
            public bool $called = false;

            public function jsonSerialize(): mixed
            {
                $this->called = true;

                return 'rc-align-center';
            }
        };
        try {
            $this->boundary()->persist(['type' => 'doc', 'content' => [[
                'type' => 'paragraph', 'attrs' => ['class' => $payload],
            ]]]);
            $this->fail('Object attributes must be rejected.');
        } catch (RichContentRejected) {
            $this->assertFalse($payload->called);
        }
    }

    public function test_native_heading_nullable_defaults_do_not_exhaust_emitted_attribute_budget(): void
    {
        // Installed Filament heading schema: all 23 global canonical defaults
        // plus native Heading.level and TextAlign.textAlign (25 JSON keys).
        $attributes = array_fill_keys(EditorDocument::ATTRIBUTES, null);
        $attributes['level'] = 2;
        $attributes['textAlign'] = 'start';
        $attributes['class'] = 'rc-align-center';
        $this->assertCount(25, $attributes);
        $state = ['type' => 'doc', 'content' => [[
            'type' => 'heading', 'attrs' => $attributes,
            'content' => [['type' => 'text', 'text' => 'Real browser heading']],
        ]]];
        $boundary = $this->boundary();
        $this->assertSame('<h2 class="rc-align-center">Real browser heading</h2>', $boundary->persist($state));
        $this->assertSame('<h2 class="rc-align-center">Real browser heading</h2>', $boundary->persist($boundary->hydrate($state)));
    }

    public function test_unknown_nullable_metadata_still_counts_toward_attribute_limit(): void
    {
        $attributes = array_fill_keys(EditorDocument::ATTRIBUTES, null);
        for ($i = 0; $i < 25; $i++) {
            $attributes['unknown-'.$i] = null;
        }
        $this->expectException(RichContentRejected::class);
        $this->expectExceptionMessage('attribute_limit');
        $this->boundary()->persist(['type' => 'doc', 'content' => [[
            'type' => 'heading', 'attrs' => $attributes,
        ]]]);
    }

    public function test_json_code_block_preserves_already_interpreted_leading_line_feeds(): void
    {
        $text = "\n\n  Synthetic code\n    second line\n";
        $state = ['type' => 'doc', 'content' => [[
            'type' => 'codeBlock', 'content' => [['type' => 'text', 'text' => $text]],
        ]]];
        $this->assertSame('<pre><code>'.$text.'</code></pre>', (new EditorDocument(new ContentPolicy))->project($state));
        $boundary = $this->boundary();
        for ($i = 0; $i < 3; $i++) {
            $html = $boundary->persist($state);
            $document = HTMLDocument::createFromString('<!doctype html><html><head></head><body>'.$html.'</body></html>', 0, 'UTF-8');
            $this->assertSame($text, $document->querySelector('pre')?->textContent);
            $state = $boundary->hydrate($html);
            $this->assertSame($text, $state['content'][0]['content'][0]['text']);
        }
    }

    public function test_raw_pre_keeps_first_html_interpretation_across_editor_cycles(): void
    {
        $boundary = $this->boundary();
        foreach ([0, 1, 2, 10] as $lineFeeds) {
            $state = $boundary->hydrate('<pre>'.str_repeat("\n", $lineFeeds)."  Synthetic raw PRE\n</pre>");
            $expected = str_repeat("\n", max(0, $lineFeeds - 1))."  Synthetic raw PRE\n";
            for ($i = 0; $i < 3; $i++) {
                $this->assertSame($expected, $state['content'][0]['content'][0]['text']);
                $this->assertStringNotContainsString('rcCodeText', json_encode($state, JSON_THROW_ON_ERROR));
                $state = $boundary->hydrate($boundary->persist($state));
            }
        }
    }

    public function test_client_cannot_supply_private_code_text_parse_metadata(): void
    {
        $text = "\n\nActual synthetic code";
        $state = $this->boundary()->hydrate(['type' => 'doc', 'content' => [[
            'type' => 'codeBlock', 'attrs' => ['rcCodeText' => 'FORGED TEXT'],
            'content' => [['type' => 'text', 'text' => $text]],
        ]]]);
        $this->assertSame($text, $state['content'][0]['content'][0]['text']);
        $this->assertStringNotContainsString('rcCodeText', json_encode($state, JSON_THROW_ON_ERROR));
        $this->assertStringNotContainsString('FORGED TEXT', json_encode($state, JSON_THROW_ON_ERROR));
    }
}
