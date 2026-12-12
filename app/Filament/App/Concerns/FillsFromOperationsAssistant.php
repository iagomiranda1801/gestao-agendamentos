<?php

namespace App\Filament\App\Concerns;

use App\Filament\App\Pages\OperationsAssistantPage;
use App\Filament\App\Pages\RegisterExpensePage;
use App\Filament\App\Support\AssistantAction;
use Filament\Facades\Filament;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Str;
use Livewire\Attributes\Locked;

trait FillsFromOperationsAssistant
{
    #[Locked]
    public ?string $assistantReview = null;

    protected function afterFill(): void
    {
        $token = request()->query('assistant');
        if (! is_string($token) || ! Str::isUuid($token) || ! OperationsAssistantPage::canAccess()) {
            return;
        }

        $key = "assistant_drafts.{$token}";
        $entry = session()->get($key);
        $action = is_array($entry) ? AssistantAction::tryFrom($entry['action']) : null;
        if ($action === null
            || $entry['expires_at'] <= now()->timestamp
            || $entry['company_id'] !== (int) Filament::getTenant()->getKey()
            || $entry['user_id'] !== auth()->id()
            || ! $action->isAllowed()
            || $action->resource() !== ($this instanceof RegisterExpensePage ? RegisterExpensePage::class : static::getResource())) {
            $this->assistantReview = 'O preenchimento está indisponível. Você pode preencher o formulário ou pedir um novo ao Assistente IA.';

            return;
        }

        session()->forget($key);
        $this->form->fill(array_replace($this->data ?? [], $entry['data']));
        $this->assistantReview = implode(' ', [
            'Confira os campos preenchidos pelo Assistente IA antes de salvar.',
            ...$entry['hints'],
        ]);
    }

    public function getSubheading(): string|Htmlable|null
    {
        return $this->assistantReview ?? parent::getSubheading();
    }
}
