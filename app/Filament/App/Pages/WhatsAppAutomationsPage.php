<?php

namespace App\Filament\App\Pages;

use App\Enums\CompanyModule;
use App\Enums\CompanyPermission;
use App\Enums\WhatsAppAutomationType;
use App\Filament\App\Concerns\RequiresCompanyModule;
use App\Filament\App\Concerns\RequiresCompanyPermission;
use App\Filament\App\Support\UsageGuide;
use App\Models\Company;
use App\Models\UsageGuideProgress;
use App\Policies\WhatsAppAutomationPolicy;
use App\Services\Company\CompanyModuleService;
use App\Services\WhatsApp\Automations\WhatsAppAutomationService;
use App\Support\CurrentCompanyAccess;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\TimePicker;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\EmbeddedSchema;
use Filament\Schemas\Components\Form;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Livewire\Attributes\Locked;
use UnitEnum;

class WhatsAppAutomationsPage extends Page
{
    use RequiresCompanyModule;
    use RequiresCompanyPermission;

    protected static ?string $slug = 'automacoes-whatsapp';

    protected static ?string $navigationLabel = 'Automações WhatsApp';

    protected static ?string $title = 'Automações WhatsApp';

    protected static ?int $navigationSort = 11;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedArrowPath;

    protected string $view = 'filament.app.pages.whatsapp-automations';

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    #[Locked]
    public ?int $automationGuideStep = null;

    #[Locked]
    public ?WhatsAppAutomationType $automationGuideType = null;

    public static function getNavigationGroup(): string|UnitEnum|null
    {
        $tenant = Filament::getTenant();

        if ($tenant instanceof Company && app(CompanyModuleService::class)->hasModule($tenant, CompanyModule::Marketing)) {
            return 'Marketing';
        }

        return 'WhatsApp';
    }

    protected static function requiredPermission(): CompanyPermission
    {
        return CompanyPermission::ManageAutomations;
    }

    public static function canAccess(): bool
    {
        if (! static::tenantHasRequiredModule()) {
            return false;
        }

        return CurrentCompanyAccess::allows(CompanyPermission::ManageAutomations);
    }

    public static function canGuideAutomations(): bool
    {
        return UsageGuide::Automations->allowed();
    }

    public static function automationGuideUrl(): string
    {
        return UsageGuide::Automations->url();
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);

        /** @var Company $company */
        $company = Filament::getTenant();
        $service = app(WhatsAppAutomationService::class);
        $birthday = $service->getOrCreate($company, WhatsAppAutomationType::Birthday);

        $data = [
            'birthday_enabled' => $birthday->is_enabled,
            'birthday_send_hour' => substr((string) $birthday->quiet_hours_start, 0, 5),
            'birthday_message_template' => $birthday->message_template,
            'birthday_coupon_text' => $birthday->coupon_text,
        ];

        if ($this->canConfigureWinBack()) {
            $winBack = $service->getOrCreate($company, WhatsAppAutomationType::WinBack);
            $data = [
                ...$data,
                'is_enabled' => $winBack->is_enabled,
                'delay_value' => $winBack->delay_value,
                'cooldown_days' => $winBack->cooldown_days,
                'quiet_hours_start' => substr((string) $winBack->quiet_hours_start, 0, 5),
                'quiet_hours_end' => substr((string) $winBack->quiet_hours_end, 0, 5),
                'message_template' => $winBack->message_template,
            ];
        }

        $this->form->fill($data);

        if (request()->query('guia') === UsageGuide::Automations->value && static::canGuideAutomations()) {
            $this->startAutomationGuide();
        }
    }

    public function hydrate(): void
    {
        if ($this->automationGuideStep !== null && ! static::canGuideAutomations()) {
            $this->closeAutomationGuide();
        }
    }

    public function startAutomationGuide(): void
    {
        abort_unless(static::canGuideAutomations(), 403);

        $this->automationGuideStep = 1;
        $this->automationGuideType = null;
        UsageGuideProgress::start(UsageGuide::Automations);
    }

    public function chooseAutomationGuideType(string $type): void
    {
        $automation = WhatsAppAutomationType::tryFrom($type);
        abort_unless(static::canGuideAutomations() && $this->automationGuideStep === 1
            && ($automation === WhatsAppAutomationType::Birthday || ($automation === WhatsAppAutomationType::WinBack && $this->canConfigureWinBack())), 403);

        $this->automationGuideType = $automation;
        $this->automationGuideStep = 2;
    }

    public function advanceAutomationGuide(): void
    {
        abort_unless(static::canGuideAutomations(), 403);

        if (in_array($this->automationGuideStep, [2, 3], true)) {
            $this->automationGuideStep++;
        }
    }

    public function closeAutomationGuide(): void
    {
        $this->reset('automationGuideStep', 'automationGuideType');
        $this->dispatch('automation-guide-closed');
    }

    public function save(): void
    {
        /** @var Company $company */
        $company = Filament::getTenant();

        abort_unless((new WhatsAppAutomationPolicy)->viewAny(auth()->user()), 403);

        $state = $this->form->getState();
        $service = app(WhatsAppAutomationService::class);

        $service->update($company, WhatsAppAutomationType::Birthday, [
            'is_enabled' => (bool) ($state['birthday_enabled'] ?? false),
            'quiet_hours_start' => $state['birthday_send_hour'] ?? '09:00',
            'message_template' => $state['birthday_message_template'] ?? '',
            'coupon_text' => $state['birthday_coupon_text'] ?? null,
        ]);

        if ($this->canConfigureWinBack()) {
            $service->update($company, WhatsAppAutomationType::WinBack, $state);
        }

        $guideComplete = $this->automationGuideStep === 4;
        if ($guideComplete) {
            UsageGuideProgress::complete(UsageGuide::Automations);
            $this->closeAutomationGuide();
        }

        Notification::make()
            ->success()
            ->title($guideComplete ? 'Guia concluído. Automações salvas.' : 'Automações salvas')
            ->send();
    }

    public function defaultForm(Schema $schema): Schema
    {
        return $schema
            ->statePath('data');
    }

    public function form(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Aniversário')
                    ->description('Uma mensagem por ano, no dia do aniversário, depois do horário escolhido (fuso da empresa). Só envia para clientes ativos, com telefone, data de nascimento e aceite de campanhas no WhatsApp. Quem nasceu em 29/02 recebe no dia 28 nos anos que não são bissextos.')
                    ->schema([
                        Toggle::make('birthday_enabled')
                            ->label('Ativar mensagem automática de aniversário')
                            ->extraFieldWrapperAttributes(['id' => 'automation-guide-birthday-settings', 'data-automation-guide-target' => 'birthday-settings'])
                            ->live(),
                        TimePicker::make('birthday_send_hour')
                            ->label('Enviar a partir das')
                            ->seconds(false)
                            ->extraFieldWrapperAttributes(['data-automation-guide-target' => 'birthday-settings'])
                            ->required(),
                        TextInput::make('birthday_coupon_text')
                            ->label('Cupom ou desconto (opcional)')
                            ->helperText('Se a mensagem tiver {cupom}, o texto entra no lugar. Senão, entra no final.')
                            ->maxLength(500)
                            ->extraFieldWrapperAttributes(['data-automation-guide-target' => 'birthday-message'])
                            ->columnSpanFull(),
                        Textarea::make('birthday_message_template')
                            ->label('Mensagem')
                            ->helperText('Placeholders: {nome}, {empresa}, {cupom}')
                            ->rows(6)
                            ->maxLength(4000)
                            ->required()
                            ->extraFieldWrapperAttributes(['id' => 'automation-guide-birthday-message', 'data-automation-guide-target' => 'birthday-message'])
                            ->columnSpanFull(),
                    ])
                    ->columns(2),
                Section::make('Quem sumiu')
                    ->description('Só envia para clientes ativos que autorizaram campanhas, sem horário futuro, cuja última visita passou do intervalo.')
                    ->schema([
                        Toggle::make('is_enabled')
                            ->label('Ativar reconquista automática')
                            ->extraFieldWrapperAttributes(['id' => 'automation-guide-win-back-settings', 'data-automation-guide-target' => 'win-back-settings'])
                            ->live(),
                        TextInput::make('delay_value')
                            ->label('Dias sem visita')
                            ->numeric()
                            ->minValue(7)
                            ->maxValue(365)
                            ->extraFieldWrapperAttributes(['data-automation-guide-target' => 'win-back-settings'])
                            ->required(fn (Get $get): bool => (bool) $get('is_enabled')),
                        TextInput::make('cooldown_days')
                            ->label('Mínimo de dias entre mensagens')
                            ->numeric()
                            ->minValue(1)
                            ->maxValue(365)
                            ->extraFieldWrapperAttributes(['data-automation-guide-target' => 'win-back-settings'])
                            ->required(),
                        TimePicker::make('quiet_hours_start')
                            ->label('Não enviar antes das')
                            ->seconds(false)
                            ->extraFieldWrapperAttributes(['data-automation-guide-target' => 'win-back-settings'])
                            ->required(),
                        TimePicker::make('quiet_hours_end')
                            ->label('Não enviar depois das')
                            ->seconds(false)
                            ->extraFieldWrapperAttributes(['data-automation-guide-target' => 'win-back-settings'])
                            ->required(),
                        Textarea::make('message_template')
                            ->label('Mensagem')
                            ->helperText('Placeholders: {nome}, {servico}, {empresa}, {placa}, {link}')
                            ->rows(8)
                            ->maxLength(4000)
                            ->required()
                            ->extraFieldWrapperAttributes(['id' => 'automation-guide-win-back-message', 'data-automation-guide-target' => 'win-back-message'])
                            ->columnSpanFull(),
                    ])
                    ->columns(2)
                    ->visible(fn (): bool => $this->canConfigureWinBack()),
            ]);
    }

    /**
     * @return array<Action>
     */
    protected function getFormActions(): array
    {
        return [
            Action::make('save')
                ->label('Salvar')
                ->extraAttributes(['data-automation-guide-target' => 'review'])
                ->submit('save'),
        ];
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                Form::make([EmbeddedSchema::make('form')])
                    ->id('whatsapp-automations-form')
                    ->livewireSubmitHandler('save')
                    ->footer([
                        Actions::make($this->getFormActions())->id('automation-guide-review'),
                    ]),
            ]);
    }

    protected function canConfigureWinBack(): bool
    {
        $tenant = Filament::getTenant();

        return $tenant instanceof Company
            && app(CompanyModuleService::class)->hasModule($tenant, CompanyModule::Marketing);
    }

    protected static function requiredCompanyModule(): CompanyModule
    {
        return CompanyModule::WhatsApp;
    }
}
