<?php

namespace Tests\Unit;

use App\Enums\Locale;
use App\Filament\RichContent\EditorContent;
use App\Support\LegacyImport\Registry;
use App\Support\Media\MediaResolver;
use App\Support\Media\MediaStatus;
use App\Support\Media\StoragePath;
use App\Support\Media\VerifiedMedia;
use App\Support\PublicContent\UrlPolicy;
use App\Support\RichContent\ContentPolicy;
use App\Support\RichContent\RenderSafeHtml;
use App\Support\RichContent\RichContentRejected;
use App\Support\RichContent\RichContentService;
use Dom\HTMLDocument;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Independent SEC-003/004/006, RCM-001/002/005 corpus.
 * Synthetic only; these tests do not certify a browser or real object verification.
 */
final class RichContentAssuranceTest extends TestCase
{
    /** @return iterable<string, array{string, string}> */
    public static function fields(): iterable
    {
        foreach (Registry::tables() as $table) {
            foreach (Registry::richFields($table) as $column) {
                yield $table.'.'.$column => [$table, $column];
            }
        }
    }

    #[DataProvider('fields')]
    public function test_every_field_retains_meaning_and_removes_executable_attributes_over_three_passes(string $table, string $column): void
    {
        $service = new RichContentService;
        $policy = new ContentPolicy;
        $input = '<p onclick="window.synthetic=1">Žena &amp; text <strong>bold</strong> <a href="http://editorial.invalid/čítanie?a=1&amp;b=2" target="_blank" rel="opener">source</a></p><script>window.synthetic=2</script>';
        $previous = null;
        for ($pass = 0; $pass < 3; $pass++) {
            $result = $service->transform($table, $column, $input, $policy);
            $document = $this->inertDocument($result->rendered->toHtml());
            $this->assertSame('Žena & text bold source', $document->body->textContent);
            $this->assertSame('bold', $document->querySelector('strong')->textContent);
            $link = $document->querySelector('a');
            $this->assertSame('http://editorial.invalid/čítanie?a=1&b=2', $link->getAttribute('href'));
            $this->assertSame('_blank', $link->getAttribute('target'));
            $this->assertSame(['noopener', 'noreferrer'], explode(' ', $link->getAttribute('rel')));
            $this->assertSame(['html', 'policy'], array_keys($result->rendered->publicValue()));
            $this->assertSame($policy->fingerprint(), $result->rendered->publicValue()['policy']);
            if ($previous !== null) {
                $this->assertSame($previous, $result->canonical->toHtml());
            }
            $previous = $input = $result->canonical->toHtml();
        }
    }

    #[DataProvider('fields')]
    public function test_every_field_preserves_nullable_empty_and_language_blank_values(string $table, string $column): void
    {
        $service = new RichContentService;
        $policy = new ContentPolicy;
        $null = $service->transform($table, $column, null, $policy);
        $this->assertNull($null->canonical);
        $this->assertNull($null->rendered);
        $this->assertSame([], $null->assets);
        foreach (['', ' ', "\n\t"] as $blank) {
            $result = $service->transform($table, $column, $blank, $policy);
            $this->assertSame($blank, $result->canonical->toHtml());
            $this->assertSame($blank, $result->rendered->publicValue()['html']);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function mutationCorpus(): iterable
    {
        yield 'math integration point' => ['<math><mtext><table><mglyph><style><!--</style><img title="--><img src=https://attacker.invalid/a onerror=window.synthetic=1>">'];
        yield 'svg foreign object' => ['<svg><foreignObject><p><img src=x onerror=window.synthetic=1></p></foreignObject></svg>'];
        yield 'noscript reparse' => ['<noscript><p title="</noscript><img src=x onerror=window.synthetic=1>">'];
        yield 'template nested active' => ['<template><svg onload="window.synthetic=1"></svg></template>'];
        yield 'table foster parenting' => ['<table><a href="java&#x09;script:window.synthetic=1"><tr><td tabindex="0" onfocus="window.synthetic=1">cell</table>'];
        yield 'body escape' => ['</body><head><base href="https://attacker.invalid"><meta http-equiv=refresh content="0;url=https://attacker.invalid"></head><body onload="window.synthetic=1">'];
        yield 'srcdoc and ping' => ['<iframe srcdoc="<script>window.synthetic=1</script>"></iframe><a href="/safe" ping="https://attacker.invalid">link</a>'];
        yield 'CSS escape' => ['<p style="background:u\\72l(https://attacker.invalid);position:fixed;inset:0;z-index:999999;--x:url(https://attacker.invalid)">safe</p>'];
        yield 'namespace and xlink' => ['<svg><a xlink:href="javascript:window.synthetic=1">bad</a></svg><p xmlns="http://www.w3.org/2000/svg" onclick="window.synthetic=1">safe</p>'];
        yield 'form controls' => ['<form action="https://attacker.invalid"><input autofocus onfocus="window.synthetic=1"><button formaction="javascript:window.synthetic=1">send</button></form>'];
        yield 'entity markup remains text' => ['<p>&lt;img src=x onerror=window.synthetic=1&gt; &amp;lt;script&amp;gt;</p>'];
        yield 'forged embed canonical node' => ['<div data-rc-embed="youtube" data-rc-id="abcdefghijk"><a href="https://www.youtube.com/watch?v=abcdefghijk"><img src="https://attacker.invalid/a"></a></div>'];
    }

    #[DataProvider('mutationCorpus')]
    public function test_parser_mutations_remain_inert_in_fragment_and_full_document_contexts(string $payload): void
    {
        $service = new RichContentService;
        $policy = new ContentPolicy;
        $input = '<p>Before</p>'.$payload.'<p>After</p>';
        for ($pass = 0; $pass < 3; $pass++) {
            $result = $service->transform('pages', 'body_sk', $input, $policy);
            $canonical = $result->canonical->toHtml();
            $this->inertDocument($canonical);
            $render = $this->inertDocument($result->rendered->toHtml());
            $this->assertStringContainsString('Before', $render->body->textContent);
            // Unclosed rawtext/foreign payloads can consume the suffix into a dropped subtree.
            // Only the prefix is guaranteed outside attacker-controlled parsing context.
            $fragment = $this->document('');
            $fragment->body->innerHTML = $result->rendered->toHtml();
            $this->inertDocument($fragment->body->innerHTML);
            $this->assertSame($canonical, $service->transform('pages', 'body_sk', $canonical, $policy)->canonical->toHtml());
            $input = $canonical;
        }
    }

    /** @return iterable<string, array{string}> */
    public static function dangerousUrls(): iterable
    {
        foreach (['javascript:window.synthetic=1', 'JaVaScRiPt:window.synthetic=1', 'data:text/html,synthetic',
            'vbscript:synthetic', '//attacker.invalid/a', '%2f%2fattacker.invalid/a', '%252f%252fattacker.invalid/a',
            'https://trusted.invalid@attacker.invalid/a', 'https://trusted.invalid\\@attacker.invalid/a',
            "java\tscript:synthetic", 'java%0ascript:synthetic', '/%252e%252e/private',
            '/a/%2e%2e/private', 'https://attacker.invalid:444/a', 'mailto:x@example.invalid?subject=synthetic',
            'https://attacker.invalid/%0d%0aHeader:synthetic'] as $index => $url) {
            yield (string) $index => [$url];
        }
    }

    #[DataProvider('dangerousUrls')]
    public function test_editorial_url_confusion_never_becomes_active_after_entity_decode(string $url): void
    {
        $this->assertNull((new UrlPolicy)->link($url)->url);
        $result = (new RichContentService)->transform('books', 'links', '<p><a href="'.htmlspecialchars($url, ENT_QUOTES, 'UTF-8').'">retained label</a></p>', new ContentPolicy);
        $link = $this->inertDocument($result->rendered->toHtml())->querySelector('a');
        $this->assertSame('retained label', $link->textContent);
        $this->assertFalse($link->hasAttribute('href'));
        $this->assertContains('unsafe_url', array_column($result->issues, 'code'));
    }

    public function test_recursive_storage_encoding_cannot_grant_downloads_through_plain_links(): void
    {
        $service = new RichContentService;
        $policy = new ContentPolicy;
        foreach (['/storage/a.pdf', '/%73torage/a.pdf', '/storage%2fa.pdf'] as $seed) {
            $reference = $seed;
            for ($level = 0; $level < 6; $level++) {
                $result = $service->transform('books', 'links', '<a href="'.$reference.'">Download</a>', $policy);
                $dom = $this->inertDocument($result->rendered->toHtml());
                $this->assertSame('Download', $dom->body->textContent);
                $this->assertSame(0, $dom->querySelectorAll('[href]')->length, $reference);
                $this->assertNull((new UrlPolicy)->publicLink($reference)->url, $reference);
                $reference = str_replace('%', '%25', $reference);
            }
        }
    }

    public function test_media_resolution_requires_unique_path_or_exact_identity_and_purpose_without_deduplication(): void
    {
        $first = new VerifiedMedia('files:7', 'shared/Žena.jpg', 'image', 'image/jpeg', 'jpg', '9007199254740993', 12, 34);
        $second = new VerifiedMedia('downloads:7', 'shared/Žena.jpg', 'image', 'image/jpeg', 'jpg', '9007199254740994');
        $download = new VerifiedMedia('downloads:8', 'shared/Žena.jpg', 'download', 'image/jpeg', 'jpg', '42');
        $resolver = new MediaResolver(new ContentPolicy(verifiedMedia: [$first, $second, $download]));
        $references = [];
        foreach ([[null, 'image'], ['files:7', 'image'], ['downloads:7', 'image'], ['files:7', 'download'],
            ['downloads:8', 'download'], ['files:8', 'image'], ['files:7', 'image']] as [$identity, $purpose]) {
            $references[] = ['reference' => '/storage/shared/%C5%BDena.jpg', 'purpose' => $purpose, 'identity' => $identity];
        }
        $results = $resolver->resolveBatch($references);
        $this->assertCount(7, $results);
        foreach ([0, 3, 5] as $index) {
            $this->assertSame(MediaStatus::Unverified, $results[$index]->status);
            $this->assertNull($results[$index]->url);
            $this->assertNull($results[$index]->publicValue());
        }
        foreach ([1 => $first, 2 => $second, 4 => $download, 6 => $first] as $index => $expected) {
            $this->assertSame(MediaStatus::VerifiedPublic, $results[$index]->status);
            $this->assertSame($expected, $results[$index]->media);
            $public = $results[$index]->publicValue();
            $this->assertSame('/storage/shared/%C5%BDena.jpg', $public['url']);
            $this->assertSame($expected->bytes, $public['bytes']);
            $this->assertNull($public['alt']);
        }
    }

    public function test_verified_images_cannot_be_rebound_by_identity_or_path_during_repeated_canonicalization(): void
    {
        $asset = new VerifiedMedia('files:7', 'approved.jpg', 'image', 'image/jpeg', 'jpg', '12');
        $service = new RichContentService;
        $policy = new ContentPolicy(verifiedMedia: [$asset]);
        foreach (['data-id="8"', 'data-id="07"', 'data-id="7e0"', 'data-id=""',
            'data-rc-identity="downloads:7"', 'data-rc-identity="files:8"'] as $identity) {
            $input = '<img src="/storage/approved.jpg" '.$identity.' alt="Supplied">';
            for ($pass = 0; $pass < 3; $pass++) {
                $result = $service->transform('books', 'body', $input, $policy);
                $document = $this->inertDocument($result->rendered->toHtml());
                $this->assertSame(0, $document->querySelectorAll('img')->length, $identity);
                $this->assertSame('Supplied', $document->body->textContent);
                $input = $result->canonical->toHtml();
            }
        }
        $result = $service->transform('books', 'body', '<img src="other.jpg" data-id="7" alt="Other">', $policy);
        $this->assertSame(0, $this->inertDocument($result->rendered->toHtml())->querySelectorAll('img')->length);
    }

    public function test_read_policy_revocation_removes_previously_verified_media_without_mutating_canonical(): void
    {
        $evidence = new VerifiedMedia('files:9', 'approved.jpg', 'image', 'image/jpeg', 'jpg', '12', 30, 40);
        $service = new RichContentService;
        $approved = new ContentPolicy(verifiedMedia: [$evidence]);
        $result = $service->transform('books', 'body', '<img src="approved.jpg" data-id="9" alt="Genuine alt">', $approved);
        $stored = $result->canonical->toHtml();
        $image = $this->inertDocument($result->rendered->toHtml())->querySelector('img');
        $this->assertSame('/storage/approved.jpg', $image->getAttribute('src'));
        $this->assertSame('30', $image->getAttribute('width'));
        $this->assertSame('40', $image->getAttribute('height'));
        foreach ([new ContentPolicy, new ContentPolicy(missingKeys: ['approved.jpg'])] as $revoked) {
            $rendered = RenderSafeHtml::fromCanonical('books', 'body', $result->canonical, $revoked);
            $dom = $this->inertDocument($rendered->toHtml());
            $this->assertSame(0, $dom->querySelectorAll('img, [src], [href]')->length);
            $this->assertSame('Genuine alt', $dom->body->textContent);
            $this->assertSame($stored, $result->canonical->toHtml());
            $this->assertNotSame($approved->fingerprint(), $rendered->publicValue()['policy']);
        }
    }

    public function test_limits_have_inclusive_positive_controls_and_explicit_one_over_failures(): void
    {
        $cases = [
            [new ContentPolicy(maxBytes: 8), '<p>x</p>', '<p>xx</p>', 'byte_limit'],
            [new ContentPolicy(maxNodes: 3), '<p>x</p>', '<p>x<b>y</b></p>', 'node_limit'],
            [new ContentPolicy(maxDepth: 2), '<p>x</p>', '<div><p>x</p></div>', 'depth_limit'],
            [new ContentPolicy(maxAttributes: 1), '<p title="a">x</p>', '<p title="a" dir="ltr">x</p>', 'attribute_limit'],
            [new ContentPolicy, '<p title="'.str_repeat('a', 4096).'">x</p>', '<p title="'.str_repeat('a', 4097).'">x</p>', 'attribute_size_limit'],
            [new ContentPolicy(maxTableCells: 2), '<table><tr><td>x</td><td>y</td></tr></table>', '<table><tr><td>x</td><td>y</td><td>z</td></tr></table>', 'table_limit'],
            [new ContentPolicy(maxGridColumns: 2), '<div data-rc-grid="2"><p>x</p></div>', '<div data-rc-grid="3"><p>x</p></div>', 'grid_limit'],
        ];
        $service = new RichContentService;
        foreach ($cases as [$policy, $atLimit, $overLimit, $reason]) {
            $positive = $service->transform('books', 'body', $atLimit, $policy);
            $this->assertStringContainsString('x', $positive->rendered->toHtml(), $reason);
            try {
                $service->transform('books', 'body', $overLimit, $policy);
                $this->fail('Missing rejection: '.$reason);
            } catch (RichContentRejected $exception) {
                $this->assertSame($reason, $exception->reason);
                $this->assertStringNotContainsString($overLimit, $exception->getMessage());
            }
        }
    }

    public function test_invalid_encoding_is_not_repaired_into_a_partial_document(): void
    {
        foreach (["\xC0\xAF", "\xED\xA0\x80", "\xF4\x90\x80\x80", "<p>a\0b</p>"] as $input) {
            try {
                (new RichContentService)->transform('pages', 'body_en', $input, new ContentPolicy);
                $this->fail('Invalid input was accepted.');
            } catch (RichContentRejected $exception) {
                $this->assertContains($exception->reason, ['invalid_utf8', 'invalid_control']);
            }
        }
    }

    public function test_policy_fingerprint_is_order_independent_but_changes_for_each_output_affecting_input(): void
    {
        $a = new VerifiedMedia('files:1', 'a.jpg', 'image', 'image/jpeg', 'jpg', '10');
        $b = new VerifiedMedia('files:2', 'b.jpg', 'image', 'image/jpeg', 'jpg', '20');
        $first = new ContentPolicy(storageOrigins: ['https://one.invalid', 'https://two.invalid'], verifiedMedia: [$a, $b], missingKeys: ['x.jpg', 'y.jpg']);
        $second = new ContentPolicy(storageOrigins: ['https://two.invalid', 'https://one.invalid'], verifiedMedia: [$b, $a], missingKeys: ['y.jpg', 'x.jpg']);
        $this->assertSame($first->fingerprint(), $second->fingerprint());
        $default = new ContentPolicy;
        foreach ([new ContentPolicy(maxBytes: 262143), new ContentPolicy(maxNodes: 9999),
            new ContentPolicy(maxDepth: 31), new ContentPolicy(maxAttributes: 23), new ContentPolicy(maxTableCells: 999),
            new ContentPolicy(maxGridColumns: 5), new ContentPolicy(storageOrigins: ['https://one.invalid']),
            new ContentPolicy(verifiedMedia: [$a]), new ContentPolicy(missingKeys: ['x.jpg']),
            new ContentPolicy(renderLocale: Locale::English)] as $changed) {
            $this->assertNotSame($default->fingerprint(), $changed->fingerprint());
        }
        $alt = new VerifiedMedia('files:1', 'a.jpg', 'image', 'image/jpeg', 'jpg', '10', alternativeText: 'Supplied');
        $this->assertNotSame((new ContentPolicy(verifiedMedia: [$a]))->fingerprint(), (new ContentPolicy(verifiedMedia: [$alt]))->fingerprint());
    }

    public function test_storage_paths_reject_encoded_separators_private_roots_and_extension_confusion(): void
    {
        foreach (['a/%2e/b.jpg', 'a/%252e%252e/b.jpg', 'a%2fb.jpg', 'a%5cb.jpg', 'a/%00b.jpg',
            'a/%c0%af.jpg', 'a/%ed%a0%80.jpg', '/%70rivate/a.jpg', 'framework/a.jpg', '.hidden/a.jpg',
            'a.phar.jpg', 'a.PHTML.jpg', 'a.svg.jpg', 'a.html', 'a.jpg?x=1', 'a.jpg#x', '//host.invalid/a.jpg'] as $path) {
            $this->assertNull(StoragePath::normalize($path), $path);
        }
        $key = 'covers/Žena kniha.JPG';
        $encoded = StoragePath::encode($key);
        $this->assertSame($key, StoragePath::normalize('/storage/'.$encoded));
        $this->assertSame('covers/%C5%BDena%20kniha.JPG', $encoded);
    }

    public function test_encoded_fragment_targets_preserve_original_target_semantics(): void
    {
        $result = (new RichContentService)->transform('books', 'body', '<h2 id="chapter">Chapter</h2><a href="#ch%61pter">Jump</a>', new ContentPolicy);
        $dom = $this->inertDocument($result->rendered->toHtml());
        $this->assertSame('#'.$dom->querySelector('h2')->getAttribute('id'), $dom->querySelector('a')->getAttribute('href'));
    }

    public function test_unsupported_embed_fallback_retains_meaningful_children_and_safe_destination(): void
    {
        $result = (new RichContentService)->transform('books', 'body', '<div data-rc-embed="unknown" data-rc-id="invalid" src="https://editorial.invalid/video"><p>Editorial explanation</p></div>', new ContentPolicy);
        $dom = $this->inertDocument($result->rendered->toHtml());
        $this->assertStringContainsString('Editorial explanation', $dom->body->textContent);
        $this->assertSame('https://editorial.invalid/video', $dom->querySelector('a')->getAttribute('href'));
        $this->assertContains('unsupported_embed', array_column($result->issues, 'code'));
    }

    public function test_private_capabilities_and_diagnostics_do_not_serialize_input_or_verification_evidence(): void
    {
        $evidence = new VerifiedMedia('files:17', 'synthetic-private-marker.jpg', 'image', 'image/jpeg', 'jpg', '19');
        $policy = new ContentPolicy(verifiedMedia: [$evidence]);
        $result = (new RichContentService)->transform('books', 'body', '<p class="synthetic-secret-overlay" onclick="syntheticPrivateMarker()">safe</p><img src="synthetic-private-marker.jpg" data-id="17" alt="Supplied">', $policy);
        $resolution = (new MediaResolver($policy))->resolveBatch([['reference' => $evidence->key, 'purpose' => 'image', 'identity' => $evidence->identity]])[0];
        foreach ([$policy, $evidence, $result, $result->canonical, $result->rendered, $resolution] as $private) {
            $this->assertSame([], json_decode(json_encode(['nested' => $private], JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR)['nested']);
        }
        $diagnostics = json_encode($result->issues, JSON_THROW_ON_ERROR);
        foreach (['synthetic-secret', 'syntheticPrivateMarker', 'synthetic-private-marker.jpg', 'files:17'] as $sentinel) {
            $this->assertStringNotContainsString($sentinel, $diagnostics);
        }
        foreach ($result->issues as $issue) {
            $this->assertSame(['code', 'count'], array_keys(get_object_vars($issue)));
            $this->assertMatchesRegularExpression('/^[a-z_]{1,64}$/D', $issue->code);
            $this->assertGreaterThan(0, $issue->count);
            $this->assertLessThanOrEqual(20000, $issue->count);
        }
    }

    public function test_unregistered_fields_fail_closed_even_with_null_or_empty_content(): void
    {
        foreach ([['books', 'title'], ['orders', 'comment'], ['pages', 'body'], ['BOOKS', 'body']] as [$table, $column]) {
            foreach ([null, '', '<p>safe</p>'] as $input) {
                try {
                    (new RichContentService)->transform($table, $column, $input, new ContentPolicy);
                    $this->fail('Unregistered field accepted.');
                } catch (RichContentRejected $exception) {
                    $this->assertSame('unsupported_field', $exception->reason);
                }
            }
        }
    }

    public function test_pre_leading_newlines_preserve_native_first_parse_text_across_canonical_and_render_passes(): void
    {
        $source = '<pre>'.str_repeat("\n", 10).'synthetic code</pre>';
        $expected = $this->document($source)->querySelector('pre')->textContent;
        $this->assertSame(str_repeat("\n", 9).'synthetic code', $expected);
        $service = new RichContentService;
        $policy = new ContentPolicy;
        $previous = null;
        for ($pass = 0; $pass < 4; $pass++) {
            $result = $service->transform('pages', 'body_sk', $source, $policy);
            $canonical = $result->canonical->toHtml();
            $this->assertSame($expected, $this->document($canonical)->querySelector('pre')->textContent, 'Canonical pass '.$pass);
            $this->assertSame($expected, $this->document($result->rendered->toHtml())->querySelector('pre')->textContent, 'Render pass '.$pass);
            if ($previous !== null) {
                $this->assertSame($previous, $canonical);
            }
            $previous = $source = $canonical;
        }
    }

    public function test_editor_json_code_block_preserves_intended_leading_newlines_through_repeated_save_and_reopen(): void
    {
        $expected = str_repeat("\n", 9).'synthetic code';
        $boundary = new EditorContent('pages', 'body_sk', new ContentPolicy);
        $state = ['type' => 'doc', 'content' => [[
            'type' => 'codeBlock', 'content' => [['type' => 'text', 'text' => $expected]],
        ]]];
        for ($pass = 0; $pass < 4; $pass++) {
            $canonical = $boundary->persist($state);
            $this->assertSame($expected, $this->document($canonical)->querySelector('pre')->textContent, 'Editor save '.$pass);
            $preview = $boundary->preview($state);
            $this->assertSame($expected, $this->document($preview['html'])->querySelector('pre')->textContent, 'Editor preview '.$pass);
            $state = $boundary->hydrate($canonical);
        }
    }

    private function document(string $html): HTMLDocument
    {
        return HTMLDocument::createFromString('<!doctype html><html><head></head><body>'.$html.'</body></html>', LIBXML_NOERROR, 'UTF-8');
    }

    private function inertDocument(string $html): HTMLDocument
    {
        $dom = $this->document($html);
        $this->assertSame(0, $dom->querySelectorAll('script, style, iframe, object, embed, svg, math, template, form, input, button, meta, base, link, video, audio, source')->length);
        foreach ($dom->querySelectorAll('*') as $element) {
            foreach ($element->attributes as $attribute) {
                $name = strtolower($attribute->name);
                $this->assertFalse(str_starts_with($name, 'on'), $name);
                $this->assertNotContains($name, ['srcdoc', 'srcset', 'ping', 'formaction', 'autofocus', 'xmlns', 'xlink:href']);
                if ($name === 'style') {
                    $this->assertDoesNotMatchRegularExpression('/url|expression|position|z-index|--|\\\\/i', $attribute->value);
                }
                if ($name === 'href') {
                    $this->assertNotNull((new UrlPolicy)->link($attribute->value)->url);
                }
                if ($name === 'src') {
                    $this->assertStringStartsWith('/storage/', $attribute->value);
                }
            }
        }

        return $dom;
    }
}
