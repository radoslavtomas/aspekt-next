<?php

namespace App\Filament\RichContent;

use Filament\Actions\Action;
use Filament\Forms\Components\RichEditor\Plugins\Contracts\RichContentPlugin;
use Filament\Forms\Components\RichEditor\RichEditorTool;
use Tiptap\Core\Extension;
use Tiptap\Core\Mark;
use Tiptap\Extensions\StarterKit;
use Tiptap\Marks;
use Tiptap\Nodes;

/**
 * Admin-only compatibility schema; not a public rendering or trust boundary.
 * Asset is an unbundled ESM using Filament's own shared Tiptap/ProseMirror.
 */
final class CanonicalEditorPlugin implements RichContentPlugin
{
    /** @return list<Extension> */
    public function getTipTapPhpExtensions(): array
    {
        return [
            new StarterKit(['codeBlock' => false]),
            new class extends Nodes\CodeBlock
            {
                /** @return array<string, array<string, mixed>> */
                public function addAttributes(): array
                {
                    return [
                        ...parent::addAttributes(),
                        // Private parse-only metadata: native PHP Tiptap trims
                        // all leading LF from individual text nodes, even PRE.
                        'rcCodeText' => [
                            'parseHTML' => static fn (\DOMNode $node): string => $node->textContent,
                            'rendered' => false,
                        ],
                    ];
                }
            },
            new Marks\Underline, new Marks\Subscript, new Marks\Superscript, new Marks\Highlight,
            new Nodes\Table, new Nodes\TableRow, new Nodes\TableCell, new Nodes\TableHeader,
            new Nodes\Details(['persist' => true]), new Nodes\DetailsSummary, new Nodes\DetailsContent,
            new class extends Extension
            {
                /** @var string */
                public static $name = 'rcAttributes';

                /** @return list<array<string, mixed>> */
                public function addGlobalAttributes(): array
                {
                    return [[
                        'types' => array_merge(array_keys(EditorDocument::TAGS), ['heading', 'link', 'rcFormat']),
                        'attributes' => array_fill_keys(EditorDocument::ATTRIBUTES, ['default' => null]),
                    ]];
                }
            },
            new class extends Mark
            {
                /** @var string */
                public static $name = 'link';

                /** @return list<array{tag: string}> */
                public function parseHTML(): array
                {
                    return [['tag' => 'a']];
                }

                /** @return array<int, mixed> */
                public function renderHTML(mixed $mark, mixed $HTMLAttributes = []): array
                {
                    return ['a', $HTMLAttributes, 0];
                }
            },
            new class extends Mark
            {
                /** @var string */
                public static $name = 'rcFormat';

                /** @return list<array{tag: string}> */
                public function parseHTML(): array
                {
                    return [['tag' => 'span[class]']];
                }

                /** @return array<int, mixed> */
                public function renderHTML(mixed $mark, mixed $HTMLAttributes = []): array
                {
                    return ['span', $HTMLAttributes, 0];
                }
            },
            new class(['tag' => 'div', 'selector' => 'div[data-rc-grid]']) extends CanonicalNode
            {
                /** @var string */
                public static $name = 'rcGrid';
            },
            new class(['tag' => 'div', 'selector' => 'div[data-rc-span]']) extends CanonicalNode
            {
                /** @var string */
                public static $name = 'rcColumn';
            },
            new class(['tag' => 'div', 'selector' => 'div[data-rc-embed]']) extends CanonicalNode
            {
                /** @var string */
                public static $name = 'rcEmbed';
            },
            new class(['tag' => 'div', 'selector' => 'div:not([data-rc-grid]):not([data-rc-span]):not([data-rc-embed]):not([data-type])']) extends CanonicalNode
            {
                /** @var string */
                public static $name = 'rcDiv';
            },
            new class(['tag' => 'img', 'selector' => 'img[data-rc-media]']) extends CanonicalNode
            {
                /** @var string */
                public static $name = 'rcImage';
            },
            new class(['tag' => 'span', 'selector' => 'span[data-rc-unavailable]']) extends CanonicalNode
            {
                /** @var string */
                public static $name = 'rcUnavailable';
            },
            new class(['tag' => 'ul', 'selector' => 'ul[data-type="taskList"]']) extends CanonicalNode
            {
                /** @var string */
                public static $name = 'taskList';
            },
            new class(['tag' => 'li', 'selector' => 'li[data-type="taskItem"]']) extends CanonicalNode
            {
                /** @var string */
                public static $name = 'taskItem';
            },
            new class(['tag' => 'caption']) extends CanonicalNode
            {
                /** @var string */
                public static $name = 'rcCaption';
            },
            new class(['tag' => 'thead']) extends CanonicalNode
            {
                /** @var string */
                public static $name = 'rcThead';
            },
            new class(['tag' => 'tbody']) extends CanonicalNode
            {
                /** @var string */
                public static $name = 'rcTbody';
            },
            new class(['tag' => 'tfoot']) extends CanonicalNode
            {
                /** @var string */
                public static $name = 'rcTfoot';
            },
            new class(['tag' => 'colgroup']) extends CanonicalNode
            {
                /** @var string */
                public static $name = 'rcColgroup';
            },
            new class(['tag' => 'col']) extends CanonicalNode
            {
                /** @var string */
                public static $name = 'rcCol';
            },
        ];
    }

    /** @return list<string> */
    public function getTipTapJsExtensions(): array
    {
        return array_map(
            static fn (string $extension): string => asset('js/filament/rich-content/canonical.js').'?extension='.$extension,
            ['bridge', 'image', 'customBlock', 'link', 'details', 'tableKit'],
        );
    }

    /** @return array<RichEditorTool> */
    public function getEditorTools(): array
    {
        return [];
    }

    /** @return array<Action> */
    public function getEditorActions(): array
    {
        return [];
    }
}
