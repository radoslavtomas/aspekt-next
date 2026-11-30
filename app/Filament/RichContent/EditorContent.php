<?php

namespace App\Filament\RichContent;

use App\Support\RichContent\ContentPolicy;
use App\Support\RichContent\RichContentRejected;
use App\Support\RichContent\RichContentService;
use Tiptap\Editor;

final readonly class EditorContent
{
    public function __construct(
        private string $table,
        private string $column,
        private ContentPolicy $policy,
    ) {}

    public function persist(mixed $state): ?string
    {
        if (is_array($state)) {
            $state = (new EditorDocument($this->policy))->project($state);
        }
        if ($state !== null && ! is_string($state)) {
            throw new RichContentRejected('editor_state_invalid');
        }

        return (new RichContentService)->transform($this->table, $this->column, $state, $this->policy)->canonical?->toHtml();
    }

    /** Native PHP Tiptap does not enforce ProseMirror content expressions.
     * @param  array<string, mixed>  $node
     * @return array<string, mixed>
     */
    private function browserStructure(array $node): array
    {
        if (($node['type'] ?? '') === 'codeBlock' && isset($node['attrs']['rcCodeText'])) {
            $text = $node['attrs']['rcCodeText'];
            unset($node['attrs']['rcCodeText']);
            $node['content'] = $text === '' ? [] : [['type' => 'text', 'text' => $text]];

            return $node;
        }
        if (($node['type'] ?? '') === 'rcEmbed') {
            // Browser embeds are inert atoms; the shared descriptor reconstructs
            // their ordinary link during the next bounded server projection.
            unset($node['content']);

            return $node;
        }
        $children = array_map(fn (array $child): array => $this->browserStructure($child), $node['content'] ?? []);
        if (in_array($node['type'] ?? '', ['doc', 'rcGrid', 'rcColumn', 'rcDiv', 'tableCell', 'tableHeader', 'taskItem', 'listItem', 'detailsContent', 'blockquote'], true)) {
            $blocks = [];
            $inline = [];
            foreach ($children as $child) {
                if (in_array($child['type'] ?? '', ['text', 'hardBreak', 'rcImage', 'rcUnavailable'], true)) {
                    $inline[] = $child;
                } else {
                    if ($inline !== []) {
                        $blocks[] = ['type' => 'paragraph', 'content' => $inline];
                        $inline = [];
                    }
                    $blocks[] = $child;
                }
            }
            if ($inline !== []) {
                $blocks[] = ['type' => 'paragraph', 'content' => $inline];
            }
            $children = $blocks === [] ? [['type' => 'paragraph']] : $blocks;
        }
        if ($children !== [] || isset($node['content'])) {
            $node['content'] = $children;
        }

        return $node;
    }

    /** @return array<string, mixed> */
    public function hydrate(mixed $state): array
    {
        $safe = $this->persist($state);

        // Only canonical HTML reaches Tiptap. There is no raw JSON trust shortcut.
        $document = (new Editor(['extensions' => (new CanonicalEditorPlugin)->getTipTapPhpExtensions()]))
            ->setContent($safe === null || $safe === '' ? '<p></p>' : $safe)->getDocument();

        return $this->browserStructure($document);
    }

    /** @return ?array{html: string, policy: string} */
    public function preview(mixed $state): ?array
    {
        return (new RichContentService)->transform($this->table, $this->column, $this->persist($state), $this->policy)->rendered?->publicValue();
    }
}
