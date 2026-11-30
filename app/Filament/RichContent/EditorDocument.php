<?php

namespace App\Filament\RichContent;

use App\Support\RichContent\ContentPolicy;
use App\Support\RichContent\EmbedDescriptor;
use App\Support\RichContent\RichContentRejected;

/**
 * Mechanical, bounded JSON projection only, NOT a sanitizer. Every result must
 * pass the shared server transformer before a Tiptap parser or preview sees it.
 * No extension callbacks, raw HTML, custom blocks, uploads or merge tags run here.
 */
final class EditorDocument
{
    public const TAGS = [
        'paragraph' => 'p', 'blockquote' => 'blockquote', 'codeBlock' => 'pre',
        'bulletList' => 'ul', 'orderedList' => 'ol', 'listItem' => 'li',
        'taskList' => 'ul', 'taskItem' => 'li', 'table' => 'table',
        'tableRow' => 'tr', 'tableHeader' => 'th', 'tableCell' => 'td',
        'rcCaption' => 'caption', 'rcThead' => 'thead', 'rcTbody' => 'tbody',
        'rcTfoot' => 'tfoot', 'rcColgroup' => 'colgroup', 'rcCol' => 'col',
        'details' => 'details', 'detailsSummary' => 'summary', 'detailsContent' => 'div',
        'rcGrid' => 'div', 'rcColumn' => 'div', 'rcDiv' => 'div', 'rcEmbed' => 'div',
        'rcImage' => 'img', 'rcUnavailable' => 'span', 'hardBreak' => 'br', 'horizontalRule' => 'hr',
    ];

    public const MARKS = [
        'bold' => 'strong', 'italic' => 'em', 'underline' => 'u', 'strike' => 's',
        'code' => 'code', 'subscript' => 'sub', 'superscript' => 'sup',
        'highlight' => 'mark', 'small' => 'small', 'lead' => 'span',
        'link' => 'a', 'rcFormat' => 'span',
    ];

    public const ATTRIBUTES = [
        'class', 'id', 'href', 'target', 'rel', 'alt', 'scope', 'colspan', 'rowspan',
        'span', 'start', 'open', 'data-type', 'data-checked', 'data-rc-grid',
        'data-rc-span', 'data-rc-layout', 'data-rc-stack', 'data-rc-embed', 'data-rc-id',
        'data-rc-media', 'data-rc-identity', 'data-rc-unavailable',
    ];

    private int $nodes = 0;

    public function __construct(private readonly ContentPolicy $policy) {}

    /** @param array<string, mixed> $document */
    public function project(array $document): string
    {
        $this->nodes = 0;
        $this->preflight($document);
        // Encoding only happens after arrays/scalars-only bounded preflight.
        try {
            $encoded = json_encode($document, JSON_THROW_ON_ERROR, $this->policy->maxDepth * 3 + 8);
        } catch (\JsonException) {
            throw new RichContentRejected('editor_document_invalid');
        }
        if (strlen($encoded) > $this->policy->maxBytes) {
            throw new RichContentRejected('byte_limit');
        }
        if (($document['type'] ?? null) !== 'doc') {
            throw new RichContentRejected('editor_document_invalid');
        }

        return $this->node($document, 0);
    }

    /** @param array<string, mixed> $document */
    private function preflight(array $document): void
    {
        $stack = [[$document, 0]];
        $items = 0;
        $bytes = 0;
        while ($stack !== []) {
            [$value, $depth] = array_pop($stack);
            if (++$items > $this->policy->maxNodes * ($this->policy->maxAttributes + 16)
                || $depth > $this->policy->maxDepth * 3 + 8) {
                throw new RichContentRejected('editor_document_limit');
            }
            if (is_array($value)) {
                if (count($value) > $this->policy->maxNodes * ($this->policy->maxAttributes + 16) - $items - count($stack)) {
                    throw new RichContentRejected('editor_document_limit');
                }
                foreach ($value as $key => $child) {
                    $bytes += strlen((string) $key);
                    if ($bytes > $this->policy->maxBytes) {
                        throw new RichContentRejected('byte_limit');
                    }
                    $stack[] = [$child, $depth + 1];
                }
            } elseif (is_string($value)) {
                $bytes += strlen($value);
                if (! mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0")) {
                    throw new RichContentRejected('editor_document_invalid');
                }
            } elseif ($value !== null && ! is_int($value) && ! is_bool($value)) {
                // No objects/resources/floats and no JsonSerializable callbacks.
                throw new RichContentRejected('editor_document_invalid');
            }
            if ($bytes > $this->policy->maxBytes) {
                throw new RichContentRejected('byte_limit');
            }
        }
    }

    /** @param array<string, mixed> $node */
    private function node(array $node, int $depth): string
    {
        if (++$this->nodes > $this->policy->maxNodes || $depth > $this->policy->maxDepth) {
            throw new RichContentRejected('editor_document_limit');
        }
        $type = $node['type'] ?? null;
        if (! is_string($type)) {
            throw new RichContentRejected('editor_document_invalid');
        }
        if (in_array($type, ['rcEmbed', 'rcImage', 'rcCol', 'hardBreak', 'horizontalRule', 'text'], true)
            && array_key_exists('content', $node) && $node['content'] !== []) {
            throw new RichContentRejected('editor_atom_content');
        }
        if ($type === 'text') {
            if (! is_string($node['text'] ?? null)) {
                throw new RichContentRejected('editor_document_invalid');
            }
            $html = self::escape($node['text']);
        } else {
            $children = $node['content'] ?? [];
            if (! is_array($children) || ! array_is_list($children)) {
                throw new RichContentRejected('editor_document_invalid');
            }
            $html = '';
            foreach ($children as $child) {
                if (! is_array($child)) {
                    throw new RichContentRejected('editor_document_invalid');
                }
                $html .= $this->node($child, $depth + 1);
                if (strlen($html) > $this->policy->maxBytes) {
                    throw new RichContentRejected('byte_limit');
                }
            }
            if ($type !== 'doc') {
                $tag = self::TAGS[$type] ?? null;
                if ($type === 'heading') {
                    $level = $node['attrs']['level'] ?? 2;
                    $tag = is_int($level) && $level >= 1 && $level <= 6 ? 'h'.$level : null;
                }
                if ($tag === null) {
                    throw new RichContentRejected('editor_node_unsupported');
                }
                if ($type === 'codeBlock') {
                    // JSON text has already been interpreted. Match native
                    // Tiptap's PRE > CODE serialization so HTML's special
                    // PRE-leading-LF rule cannot consume user text again.
                    $html = '<code>'.$html.'</code>';
                }
                if ($type === 'rcEmbed') {
                    $attrs = $node['attrs'] ?? [];
                    if (! is_array($attrs) || ! is_string($attrs['data-rc-embed'] ?? null) || ! is_string($attrs['data-rc-id'] ?? null)) {
                        throw new RichContentRejected('editor_embed_invalid');
                    }
                    try {
                        $descriptor = new EmbedDescriptor($attrs['data-rc-embed'], $attrs['data-rc-id']);
                    } catch (\InvalidArgumentException) {
                        throw new RichContentRejected('editor_embed_invalid');
                    }
                    $label = $descriptor->provider === 'youtube' ? 'Video on YouTube' : 'Video on Vimeo';
                    $html = '<a href="'.self::escape($descriptor->url()).'" rel="noopener noreferrer">'.$label.'</a>';
                }
                $html = $this->wrap($tag, $node['attrs'] ?? [], $html);
            }
        }
        $marks = $node['marks'] ?? [];
        if (! is_array($marks) || ! array_is_list($marks) || count($marks) > 16) {
            throw new RichContentRejected('editor_document_invalid');
        }
        foreach (array_reverse($marks) as $mark) {
            if (! is_array($mark) || ! is_string($mark['type'] ?? null) || ! isset(self::MARKS[$mark['type']])) {
                throw new RichContentRejected('editor_mark_unsupported');
            }
            $html = $this->wrap(self::MARKS[$mark['type']], $mark['attrs'] ?? [], $html);
        }
        if (strlen($html) > $this->policy->maxBytes) {
            throw new RichContentRejected('byte_limit');
        }

        return $html;
    }

    private function wrap(string $tag, mixed $attributes, string $html): string
    {
        if (! is_array($attributes)) {
            throw new RichContentRejected('attribute_limit');
        }
        $counted = 0;
        foreach ($attributes as $name => $value) {
            // Tiptap JSON includes every schema-global attribute as a nullable
            // default. The fixed allowlist bounds those defaults, and they
            // emit no HTML. Native level/textAlign and unknown keys still count
            // when present; no arbitrary null-key exemption is granted.
            if ($value === null && in_array($name, self::ATTRIBUTES, true)) {
                continue;
            }
            if (++$counted > $this->policy->maxAttributes) {
                throw new RichContentRejected('attribute_limit');
            }
        }
        $output = '<'.$tag;
        foreach ($attributes as $name => $value) {
            if (! in_array($name, self::ATTRIBUTES, true) || $value === null || $value === false) {
                continue;
            }
            if (! is_scalar($value) || strlen((string) $value) > 4096) {
                throw new RichContentRejected('editor_attribute_invalid');
            }
            $output .= ' '.$name.'="'.self::escape($value === true ? '' : (string) $value).'"';
        }
        $output .= '>';

        return in_array($tag, ['br', 'hr', 'img', 'col'], true) ? $output : $output.$html.'</'.$tag.'>';
    }

    private static function escape(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}
