<?php

namespace App\Filament\RichContent;

use Tiptap\Core\Node;

/** Used only on canonical HTML after the shared sanitizer. */
abstract class CanonicalNode extends Node
{
    /** @var int */
    public static $priority = 200;

    /** @return list<array{tag: string}> */
    public function parseHTML(): array
    {
        return [['tag' => $this->options['selector'] ?? $this->options['tag']]];
    }

    /** @return array<string, array{default: null}> */
    public function addAttributes(): array
    {
        return array_fill_keys(EditorDocument::ATTRIBUTES, ['default' => null]);
    }

    /** @return array<int, mixed> */
    public function renderHTML(mixed $node, mixed $HTMLAttributes = []): array
    {
        return in_array($this->options['tag'], ['img', 'col'], true)
            ? [$this->options['tag'], $HTMLAttributes]
            : [$this->options['tag'], $HTMLAttributes, 0];
    }
}
