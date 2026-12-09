<?php

namespace App\Filament\App\Pages;

use App\Models\Company;
use App\Models\User;
use App\Services\Beauty\BeautyFlowDefinition;
use App\Services\Beauty\BeautyFlowService;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Livewire\Attributes\Locked;
use UnitEnum;

class BeautyAiFlowPage extends Page
{
    protected static ?string $slug = 'fluxos-ia-beleza';

    protected static ?string $navigationLabel = 'Fluxos';

    protected static ?string $title = 'Fluxos';

    protected static string|UnitEnum|null $navigationGroup = 'Atendimento com IA';

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedChatBubbleLeftRight;

    protected string $view = 'filament.app.pages.beauty-ai-flow';

    public array $data = [];

    #[Locked]
    public int $revision = 1;

    public string $previewInput = '';

    #[Locked]
    public ?string $previewMenu = null;

    #[Locked]
    public ?string $previewReply = null;

    public static function canAccess(): bool
    {
        return Filament::getTenant() instanceof Company && auth()->user() instanceof User
            && app(BeautyFlowService::class)->allows(Filament::getTenant(), auth()->user());
    }

    public function mount(BeautyFlowService $flows): void
    {
        abort_unless(static::canAccess(), 403);
        $flow = $flows->draft(Filament::getTenant(), auth()->user());
        $this->revision = $flow->revision;
        $this->form->fill($flow->draft);
    }

    public function form(Schema $schema): Schema
    {
        $openings = [];
        foreach (BeautyFlowDefinition::DESTINATIONS as $key => $label) {
            $openings[] = Textarea::make("openings.{$key}")->label($label)->rows(2)
                ->placeholder(BeautyFlowDefinition::OPENINGS[$key])->maxLength(400);
        }

        return $schema->statePath('data')->components([
            Section::make('Menu inicial')->schema([
                Textarea::make('greeting')->label('Saudação')->required()->rows(2)->maxLength(300),
                Repeater::make('options')->label('Opções do menu')->schema([
                    TextInput::make('label')->label('Texto no WhatsApp')->required()->maxLength(120),
                    Select::make('destination')->label('Destino')->options(BeautyFlowDefinition::DESTINATIONS)->required(),
                    Toggle::make('enabled')->label('Ativa')->default(true),
                ])->minItems(1)->maxItems(9)->reorderableWithButtons()->columns(3)->addActionLabel('Adicionar opção'),
            ]),
            Section::make('Primeira mensagem de cada caminho')->schema($openings)->columns(2)->collapsible(),
        ]);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('preview')->label('Prévia')->color('gray')->action(fn () => $this->simulate()),
            Action::make('draft')->label('Salvar rascunho')->color('gray')->action(fn () => $this->save()),
            Action::make('publish')->label('Publicar versão')->requiresConfirmation()
                ->modalDescription('O novo menu será usado nos próximos atendimentos. Quem já recebeu um menu continua naquela versão até a escolha ou a expiração.')
                ->action(fn () => $this->save(publish: true)),
        ];
    }

    public function simulate(): void
    {
        abort_unless(static::canAccess(), 403);
        $definition = BeautyFlowDefinition::validate($this->form->getState());
        $this->previewMenu = BeautyFlowDefinition::menu($definition);
        $input = trim($this->previewInput);
        $destination = BeautyFlowDefinition::selection($definition, $input)
            ?? BeautyFlowDefinition::directDestination($input);
        $this->previewReply = $destination !== null
            ? BeautyFlowDefinition::opening($definition, $destination)
            : ($input === '' ? null : 'Me conta um pouco mais pra eu entender como posso te ajudar?');
    }

    public function save(bool $publish = false): void
    {
        abort_unless(static::canAccess(), 403);
        $flow = app(BeautyFlowService::class)->save(
            Filament::getTenant(),
            auth()->user(),
            $this->form->getState(),
            $this->revision,
            $publish,
        );
        $this->revision = $flow->revision;
        Notification::make()->success()->title($publish ? 'Versão publicada' : 'Rascunho salvo')->send();
    }
}
