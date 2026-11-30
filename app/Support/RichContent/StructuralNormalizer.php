<?php

namespace App\Support\RichContent;

use App\Enums\Locale;
use App\Support\Media\MediaResolution;
use App\Support\Media\MediaResolver;
use App\Support\Media\MediaStatus;
use App\Support\Media\StoragePath;
use App\Support\PublicContent\UrlPolicy;
use Dom\Element;
use Dom\HTMLDocument;
use Dom\Node;
use Dom\Text;
use Symfony\Component\HtmlSanitizer\HtmlSanitizer;
use Symfony\Component\HtmlSanitizer\HtmlSanitizerConfig;

/** Per-operation state only. Input is parsed with the native HTML5 DOM, never an HTML regex. */
final class StructuralNormalizer implements \JsonSerializable
{
    use DoesNotSerialize;

    public const ELEMENTS = ['p', 'br', 'strong', 'em', 'u', 's', 'del', 'mark', 'small', 'sub', 'sup', 'span', 'a',
        'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'blockquote', 'pre', 'code', 'hr', 'ul', 'ol', 'li', 'div',
        'table', 'caption', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td', 'colgroup', 'col', 'details', 'summary', 'img'];

    private const DROP = ['script', 'style', 'svg', 'math', 'template', 'object', 'embed', 'applet', 'noscript',
        'form', 'button', 'select', 'textarea', 'option', 'link', 'meta', 'base', 'audio', 'video', 'source'];

    private const COMPLEX = ['table', 'caption', 'thead', 'tbody', 'tfoot', 'tr', 'th', 'td', 'colgroup', 'col', 'details', 'summary', 'img', 'iframe'];

    public const LAYOUTS = ['responsive', 'asymetric-left-thirds', 'asymetric-right-thirds', 'asymetric-left-fourths', 'asymetric-right-fourths'];

    public const BREAKPOINTS = ['sm', 'md', 'lg', 'xl', '2xl'];

    /** @var array<string, int> */
    private array $counts = [];

    /** @var array<string, string> */
    private array $anchors = [];

    /** @var array<string, true> */
    private array $emittedAnchors = [];

    /** @var list<array{reference: string, purpose: string, identity: ?string}> */
    public array $assets = [];

    /** @var list<EmbedDescriptor> */
    public array $embeds = [];

    /** @var array<int, MediaResolution> */
    private array $resolved = [];

    /** @var list<Element> */
    private array $imageNodes = [];

    public function __construct(private readonly ContentPolicy $policy, private readonly bool $compact, private readonly bool $render = false) {}

    public function normalize(string $html): string
    {
        if (strlen($html) > $this->policy->maxBytes) {
            throw new RichContentRejected('byte_limit');
        }
        if (! mb_check_encoding($html, 'UTF-8')) {
            throw new RichContentRejected('invalid_utf8');
        }
        if (str_contains($html, "\0")) {
            throw new RichContentRejected('invalid_control');
        }
        if (trim($html) === '') {
            return $html;
        }
        try {
            $document = HTMLDocument::createFromString('<!doctype html><html><head></head><body></body></html>', 0, 'UTF-8');
            $body = $document->body;
            if ($body === null) {
                throw new RichContentRejected('parser_failure');
            }
            // Fragment parsing cannot escape into an active head/body context.
            @$body->innerHTML = $html;
            $this->preflight($body);
            $normalized = $this->children($body);
            $config = (new HtmlSanitizerConfig)->withMaxInputLength(-1)->allowRelativeLinks()->allowRelativeMedias()
                ->allowLinkSchemes(['http', 'https', 'mailto', 'tel'])->allowMediaSchemes([]);
            foreach (self::ELEMENTS as $tag) {
                $config = $config->allowElement($tag, ['class', 'style', 'id', 'href', 'rel', 'target', 'title', 'alt', 'src', 'width', 'height',
                    'scope', 'colspan', 'rowspan', 'span', 'start', 'open', 'data-type', 'data-checked',
                    'data-rc-grid', 'data-rc-span', 'data-rc-layout', 'data-rc-stack', 'data-rc-embed', 'data-rc-id', 'data-rc-media', 'data-rc-identity', 'data-rc-unavailable']);
            }
            $safe = (new HtmlSanitizer($config))->sanitize($normalized);
            // Sanitation must not silently erase a supported structure or alter normalized semantics.
            if ($safe !== $normalized) {
                $this->issue('sanitizer_normalized');
            }

            return $safe;
        } catch (RichContentRejected $failure) {
            throw $failure;
        } catch (\Throwable) {
            throw new RichContentRejected('parser_failure');
        }
    }

    private function preflight(Element $root): void
    {
        $stack = [[$root, 0]];
        $nodes = 0;
        $cells = 0;
        $images = [];
        $ids = [];
        while ($stack !== []) {
            [$node, $depth] = array_pop($stack);
            if (++$nodes > $this->policy->maxNodes) {
                throw new RichContentRejected('node_limit');
            }
            if ($depth > $this->policy->maxDepth) {
                throw new RichContentRejected('depth_limit');
            }
            if ($node instanceof Element) {
                if ($node->attributes->length > $this->policy->maxAttributes) {
                    throw new RichContentRejected('attribute_limit');
                }
                foreach ($node->attributes as $attribute) {
                    if (strlen($attribute->value) > 4096) {
                        throw new RichContentRejected('attribute_size_limit');
                    }
                }
                if (in_array($node->localName, ['td', 'th'], true) && ++$cells > $this->policy->maxTableCells) {
                    throw new RichContentRejected('table_limit');
                }
                $id = self::attribute($node, 'id');
                if ($id !== '' && strlen($id) <= 128) {
                    $ids[] = $id;
                }
                $linkOrEmbed = $node->localName === 'a' || $node->localName === 'iframe'
                    || ($node->localName === 'div' && $node->hasAttribute('data-rc-embed'));
                if ($node->localName === 'img' || ($linkOrEmbed && $this->isAttachment($node))) {
                    $images[] = $node;
                }
            }
            // Reverse traversal preserves source order for diagnostics/reference batches.
            foreach (array_reverse(iterator_to_array($node->childNodes)) as $child) {
                $stack[] = [$child, $depth + 1];
            }
        }
        $reserved = [];
        foreach ($ids as $id) {
            if (preg_match('/^rc-[0-9a-f]{16}$/D', $id)) {
                $reserved[$id] = true;
            }
        }
        $used = [];
        foreach ($ids as $id) {
            if (isset($this->anchors[$id])) {
                continue;
            }
            if (isset($reserved[$id])) {
                $allocated = $id;
            } else {
                $allocated = 'rc-'.substr(hash('sha256', $id), 0, 16);
                $attempt = 0;
                while (isset($reserved[$allocated]) || isset($used[$allocated])) {
                    $allocated = 'rc-'.substr(hash('sha256', $id.':'.++$attempt), 0, 16);
                }
            }
            $this->anchors[$id] = $allocated;
            $used[$allocated] = true;
        }
        foreach ($images as $image) {
            $identity = self::attribute($image, 'data-rc-identity');
            if ($identity === '' && $image->hasAttribute('data-id')) {
                $id = self::attribute($image, 'data-id');
                $identity = preg_match('/^[1-9][0-9]{0,19}$/D', $id) ? 'files:'.$id : 'forged';
            }
            if ($identity !== '' && ! preg_match('/^(files|downloads):[1-9][0-9]{0,19}$/D', $identity)) {
                $identity = 'forged';
            }
            $reference = $this->mediaReference($image);
            $this->assets[] = ['reference' => $reference, 'purpose' => $image->localName === 'img' ? 'image' : 'download', 'identity' => $identity === '' ? null : $identity];
        }
        $this->resolved = (new MediaResolver($this->policy))->resolveBatch($this->assets);
        $this->imageNodes = $images;
        foreach ($this->imageNodes as $index => $image) {
            // object IDs are private per-call lookup keys, never persisted.
            $this->resolved[spl_object_id($image) + 100000] = $this->resolved[$index];
        }
    }

    private function children(Node $node): string
    {
        $html = '';
        foreach ($node->childNodes as $child) {
            $part = $this->node($child);
            if ($html === '' && $node instanceof Element && $node->localName === 'pre' && str_starts_with($part, "\n")) {
                // The first source parse applies HTML5's intended initial-LF rule once.
                // A transparent wrapper keeps subsequent sanitizer/browser parses from consuming it again.
                $part = $this->element('span', [], $part);
            }
            $html .= $part;
        }

        return $html;
    }

    private function node(Node $node): string
    {
        if ($node instanceof Text) {
            if (str_contains($node->textContent, '{{') || str_contains($node->textContent, '}}')) {
                $this->issue('merge_tag_text');
            }

            return self::escape($node->textContent);
        }
        if (! $node instanceof Element) {
            $this->issue('unsupported_node');

            return '';
        }
        $this->reviewAttributes($node);
        $tag = $node->localName;
        if ($node->namespaceURI !== 'http://www.w3.org/1999/xhtml' || in_array($tag, self::DROP, true)) {
            $this->issue('unsafe_element');

            return '';
        }
        if ($this->compact && (in_array($tag, self::COMPLEX, true) || $this->grid($node) !== null || $node->hasAttribute('data-rc-embed'))) {
            throw new RichContentRejected('profile_structure');
        }
        if ($tag === 'iframe' || ($tag === 'div' && $node->hasAttribute('data-rc-embed'))) {
            return $this->embed($node);
        }
        if ($tag === 'input') {
            $this->issue('inert_task_control');

            return '';
        }
        if (! in_array($tag, self::ELEMENTS, true)) {
            $this->issue('unsupported_element');

            return $this->children($node);
        }
        if ($tag === 'img') {
            return $this->image($node);
        }
        if ($tag === 'a' && $this->isAttachment($node)) {
            return $this->attachment($node);
        }
        $attrs = [];
        if ($node->hasAttribute('id')) {
            $id = self::attribute($node, 'id');
            if (isset($this->anchors[$id]) && ! isset($this->emittedAnchors[$id])) {
                $attrs['id'] = $this->anchors[$id];
                $this->emittedAnchors[$id] = true;
            } elseif (isset($this->anchors[$id])) {
                $this->issue('duplicate_anchor');
            }
        }
        $classes = StyleTokens::classes(self::attribute($node, 'class'), self::attribute($node, 'style'));
        if ($classes !== []) {
            $attrs['class'] = implode(' ', $classes);
            $declarations = StyleTokens::declarations($classes);
            if ($this->render && $declarations !== '') {
                $attrs['style'] = $declarations;
            }
        }
        $grid = $this->grid($node);
        if ($grid !== null) {
            $attrs['data-rc-grid'] = (string) $grid;
        }
        $span = $this->gridSpan($node);
        if ($span !== null) {
            $attrs['data-rc-span'] = (string) $span;
        }
        if ($grid !== null) {
            $layout = self::attribute($node, 'data-rc-layout') ?: self::attribute($node, 'type');
            if (in_array($layout, self::LAYOUTS, true)) {
                $attrs['data-rc-layout'] = $layout;
            } elseif ($layout !== '') {
                throw new RichContentRejected('unsupported_grid_layout');
            }
            $breakpoint = self::attribute($node, 'data-rc-stack') ?: self::attribute($node, 'data-from-breakpoint') ?: self::attribute($node, 'data-stack-at');
            if (in_array($breakpoint, self::BREAKPOINTS, true)) {
                $attrs['data-rc-stack'] = $breakpoint;
            } elseif ($breakpoint !== '') {
                throw new RichContentRejected('unsupported_grid_breakpoint');
            }
        }
        if ($tag === 'span' && in_array(self::attribute($node, 'data-rc-unavailable'), ['unsafe', 'missing', 'unverified', 'unsupported'], true)) {
            $attrs['data-rc-unavailable'] = self::attribute($node, 'data-rc-unavailable');
        }
        if ($tag === 'div' && self::attribute($node, 'data-type') === 'detailsContent') {
            $attrs['data-type'] = 'detailsContent';
        }
        if ($tag === 'a') {
            $href = self::attribute($node, 'href');
            if ($href !== '') {
                $safeHref = $this->linkHref($href);
                if ($safeHref !== null) {
                    $attrs['href'] = $safeHref;
                } else {
                    $this->issue('unsafe_url');
                }
            }
            if (self::attribute($node, 'target') === '_blank' && isset($attrs['href'])) {
                $attrs['target'] = '_blank';
                $attrs['rel'] = 'noopener noreferrer';
            }
        }
        if (in_array($tag, ['ul', 'li'], true)) {
            $type = self::attribute($node, 'data-type');
            $checkedList = in_array('checked-list', explode(' ', self::attribute($node, 'class')), true);
            $checkedParent = $node->parentNode instanceof Element
                && in_array('checked-list', explode(' ', self::attribute($node->parentNode, 'class')), true);
            if ($tag === 'ul' && $checkedList) {
                $type = 'taskList';
            }
            if ($tag === 'li' && $checkedParent) {
                $type = 'taskItem';
            }
            if (($tag === 'ul' && $type === 'taskList') || ($tag === 'li' && $type === 'taskItem')) {
                $attrs['data-type'] = $type;
                if ($tag === 'li') {
                    $attrs['data-checked'] = $checkedParent || self::attribute($node, 'data-checked') === 'true' ? 'true' : 'false';
                }
            }
        }
        if ($tag === 'details' && $node->hasAttribute('open')) {
            $attrs['open'] = '';
        }
        if ($tag === 'th' && in_array(self::attribute($node, 'scope'), ['row', 'col', 'rowgroup', 'colgroup'], true)) {
            $attrs['scope'] = self::attribute($node, 'scope');
        }
        foreach (match ($tag) {
            'td', 'th' => ['colspan', 'rowspan'],
            'col', 'colgroup' => ['span'],
            'ol' => ['start'],
            default => [],
        } as $name) {
            if ($node->hasAttribute($name)) {
                $value = self::attribute($node, $name);
                if (! preg_match('/^[1-9][0-9]{0,2}$/D', $value) || (int) $value > ($name === 'start' ? 999 : 100)) {
                    throw new RichContentRejected('table_or_list_value_limit');
                }
                $attrs[$name] = $value;
            }
        }
        foreach ($node->attributes as $attribute) {
            if (str_starts_with(strtolower($attribute->name), 'on') || ! in_array($attribute->name, ['id', 'class', 'style', 'href', 'target', 'rel', 'data-type', 'data-checked', 'open', 'scope', 'colspan', 'rowspan', 'span', 'start', 'data-rc-grid', 'data-rc-span', 'data-rc-layout', 'data-rc-stack', 'data-rc-unavailable', 'data-cols', 'data-span', 'data-col-span', 'data-from-breakpoint', 'data-stack-at', 'type', 'cols', 'data-youtube-video', 'data-vimeo-video'], true)) {
                $this->issue('attribute_removed');
            }
        }

        $content = in_array($tag, ['br', 'hr', 'col'], true) ? null : $this->children($node);
        if ($this->render && $tag === 'li' && ($attrs['data-type'] ?? '') === 'taskItem') {
            $checked = ($attrs['data-checked'] ?? '') === 'true';
            $label = $this->policy->renderLocale === Locale::English
                ? ($checked ? 'Completed task: ' : 'Incomplete task: ')
                : ($checked ? 'Dokončená úloha: ' : 'Nedokončená úloha: ');
            $content = $this->element('span', ['class' => 'rc-task-state'], self::escape($label)).$content;
        }

        return $this->element($tag, $attrs, $content);
    }

    private function image(Element $node): string
    {
        $resolution = $this->resolved[spl_object_id($node) + 100000];
        $alt = $node->hasAttribute('alt') ? self::attribute($node, 'alt') : null;
        if ($alt === null || $alt === '') {
            $this->issue('missing_alternative_text');
        }
        $reference = $node->hasAttribute('data-rc-media') ? self::attribute($node, 'data-rc-media') : self::attribute($node, 'src');
        $key = StoragePath::normalize($reference, $this->policy->storageOrigins);
        if ($resolution->status !== MediaStatus::VerifiedPublic) {
            $this->issue('media_'.$resolution->status->value);
        }
        if ($key === null || $this->render && $resolution->status !== MediaStatus::VerifiedPublic) {
            return $this->element('span', ['data-rc-unavailable' => $resolution->status->value], self::escape($alt ?? ''));
        }
        $attrs = [];
        if ($alt !== null) {
            $attrs['alt'] = $alt;
        }
        if (! $this->render) {
            $attrs['data-rc-media'] = $key;
            $identity = self::attribute($node, 'data-rc-identity');
            if ($identity === '' && $node->hasAttribute('data-id')) {
                $id = self::attribute($node, 'data-id');
                $identity = preg_match('/^[1-9][0-9]{0,19}$/D', $id) ? 'files:'.$id : 'forged';
            }
            if ($identity !== '') {
                // A forged ID remains a failing identity on every canonical/read pass.
                $attrs['data-rc-identity'] = $identity;
            }
        } else {
            $attrs['src'] = $resolution->url;
            if ($resolution->media?->width !== null) {
                $attrs['width'] = (string) $resolution->media->width;
            }
            if ($resolution->media?->height !== null) {
                $attrs['height'] = (string) $resolution->media->height;
            }
        }

        return $this->element('img', $attrs, null);
    }

    private function isAttachment(Element $node): bool
    {
        return $node->hasAttribute('data-rc-media') || $node->hasAttribute('data-id')
            || StoragePath::isReference($this->mediaReference($node), $this->policy->storageOrigins);
    }

    private function mediaReference(Element $node): string
    {
        return $node->hasAttribute('data-rc-media') ? self::attribute($node, 'data-rc-media')
            : self::attribute($node, $node->localName === 'a' ? 'href' : 'src');
    }

    private function linkHref(string $href): ?string
    {
        $safe = (new UrlPolicy)->publicLink($href, $this->policy->storageOrigins)->url;
        if ($safe !== null && str_starts_with($safe, '#')) {
            // A browser decodes a fragment once when matching the document ID, not recursively.
            $id = rawurldecode(substr($safe, 1));
            if (! isset($this->anchors[$id]) && ($id === '' || strtolower($id) === 'top')) {
                return $safe;
            }
            $safe = '#'.($this->anchors[$id] ?? (preg_match('/^rc-[0-9a-f]{16}$/D', $id) ? $id : 'rc-'.substr(hash('sha256', $id), 0, 16)));
        }

        return $safe;
    }

    private function attachment(Element $node, ?string $content = null): string
    {
        $resolution = $this->resolved[spl_object_id($node) + 100000];
        $reference = $this->mediaReference($node);
        $key = StoragePath::normalize($reference, $this->policy->storageOrigins);
        $content ??= $this->children($node);
        if ($resolution->status !== MediaStatus::VerifiedPublic) {
            $this->issue('media_'.$resolution->status->value);
        }
        if ($key === null || $this->render && $resolution->status !== MediaStatus::VerifiedPublic) {
            return $this->element('span', ['data-rc-unavailable' => $resolution->status->value], $content);
        }
        if ($this->render) {
            return $this->element('a', ['href' => $resolution->url], $content);
        }
        $attrs = ['data-rc-media' => $key];
        $identity = self::attribute($node, 'data-rc-identity');
        if ($identity === '' && $node->hasAttribute('data-id')) {
            $id = self::attribute($node, 'data-id');
            $identity = preg_match('/^[1-9][0-9]{0,19}$/D', $id) ? 'files:'.$id : 'forged';
        }
        if ($identity !== '') {
            $attrs['data-rc-identity'] = $identity;
        }

        return $this->element('a', $attrs, $content);
    }

    private function embed(Element $node): string
    {
        $urls = new UrlPolicy;
        $descriptor = null;
        if ($node->localName === 'iframe') {
            $descriptor = $urls->embed(self::attribute($node, 'src'));
        } else {
            $provider = self::attribute($node, 'data-rc-embed');
            $id = self::attribute($node, 'data-rc-id');
            try {
                $descriptor = new EmbedDescriptor($provider, $id);
                $children = array_values(array_filter(iterator_to_array($node->childNodes),
                    static fn (Node $child): bool => ! ($child instanceof Text && trim($child->textContent) === '')));
                $expectedLabel = $provider === 'youtube' ? 'Video on YouTube' : 'Video on Vimeo';
                if (count($children) !== 1 || ! $children[0] instanceof Element
                    || $children[0]->localName !== 'a' || self::attribute($children[0], 'href') !== $descriptor->url()
                    || $children[0]->textContent !== $expectedLabel) {
                    $descriptor = null;
                    $this->issue('invalid_embed');
                }
            } catch (\InvalidArgumentException) {
                $this->issue('invalid_embed');
            }
        }
        if ($descriptor === null) {
            $this->issue('unsupported_embed');
            $content = $this->children($node);
            $reference = self::attribute($node, 'src');
            if ($reference === '') {
                return $content;
            }
            if ($this->isAttachment($node)) {
                // Resolved with all other references in preflight, never a special URL escape hatch.
                $fallback = $this->attachment($node, 'Video');
            } else {
                $url = $this->linkHref($reference);
                if ($url === null) {
                    $this->issue('unsafe_url');

                    return $content;
                }
                $fallback = $this->element('a', ['href' => $url], 'Video');
            }

            // Keep supplied rich children separate: wrapping them can create invalid nested anchors.
            return $content === '' ? $fallback : $this->element('div', [], $content.$fallback);
        }
        $this->embeds[] = $descriptor;
        $label = $descriptor->provider === 'youtube' ? 'Video on YouTube' : 'Video on Vimeo';
        $link = $this->element('a', ['href' => $descriptor->url(), 'rel' => 'noopener noreferrer'], $label);

        $inert = $this->element('div', ['data-rc-embed' => $descriptor->provider, 'data-rc-id' => $descriptor->id], $link);
        $fallback = $node->localName === 'iframe' ? $this->children($node) : '';

        return $fallback === '' ? $inert : $this->element('div', [], $inert.$fallback);
    }

    private function grid(Element $node): ?int
    {
        if ($node->localName !== 'div') {
            return null;
        }
        $value = self::attribute($node, 'data-rc-grid');
        $classes = explode(' ', self::attribute($node, 'class'));
        $knownGrid = array_intersect(['grid-layout', 'filament-tiptap-grid', 'filament-tiptap-grid-builder'], $classes) !== [];
        if ($value === '' && $knownGrid) {
            $value = self::attribute($node, 'data-cols') ?: self::attribute($node, 'cols');
            if (str_starts_with(self::attribute($node, 'type'), 'asymetric-')) {
                $value = '2';
            }
        }
        if ($value === '' && self::attribute($node, 'data-type') === 'grid') {
            $value = self::attribute($node, 'data-cols');
            if ($value === '') {
                $style = self::attribute($node, 'style');
                if (preg_match('/(?:^|;)\s*grid-template-columns\s*:\s*repeat\(\s*([1-9][0-9]?)\s*,\s*(?:minmax\(0,\s*1fr\)|1fr)\s*\)\s*(?:;|$)/i', $style, $match)) {
                    $value = $match[1];
                }
            }
        }
        if ($value === '' && $knownGrid) {
            if (preg_match('/(?:^|;)\s*(?:--cols|grid-template-columns)\s*:\s*repeat\(\s*([1-9][0-9]?)\s*,\s*(?:minmax\(0,\s*1fr\)|1fr)\s*\)\s*(?:;|$)/i', self::attribute($node, 'style'), $match)) {
                $value = $match[1];
            } else {
                throw new RichContentRejected('unsupported_grid_structure');
            }
        }
        if ($value === '') {
            return null;
        }
        if (! preg_match('/^[1-9][0-9]?$/D', $value) || (int) $value > $this->policy->maxGridColumns) {
            throw new RichContentRejected('grid_limit');
        }

        return (int) $value;
    }

    private function gridSpan(Element $node): ?int
    {
        $value = self::attribute($node, 'data-rc-span');
        $knownColumn = array_intersect(['grid-layout-col', 'filament-tiptap-grid__column', 'filament-tiptap-grid-builder__column'], explode(' ', self::attribute($node, 'class'))) !== [];
        if ($value === '' && $knownColumn) {
            $value = self::attribute($node, 'data-col-span');
        }
        if ($value === '' && in_array(self::attribute($node, 'data-type'), ['gridColumn', 'grid-column'], true)) {
            $value = self::attribute($node, 'data-span') ?: '1';
        }
        if ($value === '' && $knownColumn) {
            $value = '1';
            if (preg_match('/(?:^|;)\s*(?:--col-span|grid-column)\s*:\s*span\s+([1-9][0-9]?)(?:\s*\/\s*span\s+\1)?\s*(?:;|$)/i', self::attribute($node, 'style'), $match)) {
                $value = $match[1];
            }
        }
        if ($value === '') {
            return null;
        }
        if (! preg_match('/^[1-9][0-9]?$/D', $value) || (int) $value > $this->policy->maxGridColumns) {
            throw new RichContentRejected('grid_limit');
        }

        return (int) $value;
    }

    /** @param array<string, string|null> $attributes */
    private function element(string $tag, array $attributes, ?string $content): string
    {
        ksort($attributes);
        $html = '<'.$tag;
        foreach ($attributes as $name => $value) {
            if ($value !== null) {
                $html .= ' '.$name.'="'.self::escape($value).'"';
            }
        }
        $html .= '>';

        return $content === null ? $html : $html.$content.'</'.$tag.'>';
    }

    private static function attribute(Element $node, string $name): string
    {
        return $node->getAttribute($name) ?? '';
    }

    private function reviewAttributes(Element $node): void
    {
        foreach ($node->attributes as $attribute) {
            if (str_starts_with(strtolower($attribute->name), 'on') || in_array($attribute->name, ['srcdoc', 'srcset', 'formaction'], true)) {
                $this->issue('attribute_removed');
            }
        }
        foreach (explode(' ', self::attribute($node, 'class')) as $class) {
            if ($class !== '' && StyleTokens::classes($class, '') === []
                && ! in_array($class, ['grid-layout', 'grid-layout-col', 'filament-tiptap-grid', 'filament-tiptap-grid__column',
                    'filament-tiptap-grid-builder', 'filament-tiptap-grid-builder__column', 'checked-list'], true)) {
                $this->issue('class_removed');
            }
        }
        if ($node->hasAttribute('style')) {
            $this->issue('style_normalized');
        }
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private function issue(string $code): void
    {
        $this->counts[$code] = min(($this->counts[$code] ?? 0) + 1, 20000);
    }

    /** @return list<ReviewIssue> */
    public function issues(): array
    {
        ksort($this->counts);
        $issues = [];
        foreach ($this->counts as $code => $count) {
            $issues[] = new ReviewIssue($code, $count);
        }

        return $issues;
    }

    /** @return list<MediaResolution> */
    public function media(): array
    {
        return array_values(array_slice($this->resolved, 0, count($this->assets), true));
    }
}
