<?php

namespace Tests\Support;

use App\Filament\RichContent\CanonicalRichEditor;
use App\Support\RichContent\ContentPolicy;
use Filament\Schemas\Concerns\InteractsWithSchemas;
use Filament\Schemas\Contracts\HasSchemas;
use Filament\Schemas\Schema;
use Livewire\Component;

/** Synthetic test-only form; not registered by any application route/provider. */
class RichContentEditorHarness extends Component implements HasSchemas
{
    use InteractsWithSchemas;

    /** @var array<string, mixed> */
    public array $data = [];

    public ?string $saved = null;

    public function mount(?string $fixture = '<p>Synthetic editor</p>'): void
    {
        $this->form->fill(['body' => $fixture]);
    }

    public function form(Schema $schema): Schema
    {
        return $schema->components([
            CanonicalRichEditor::make('body')
                ->forContent('pages', 'body_sk', new ContentPolicy),
        ])->statePath('data');
    }

    public function save(): void
    {
        $this->saved = $this->form->getState()['body'];
    }

    public function reopen(): void
    {
        $this->form->fill(['body' => $this->saved]);
    }

    public function render(): string
    {
        return '<div><form wire:submit="save">{{ $this->form }}<button type="submit">Save synthetic</button></form></div>';
    }
}
