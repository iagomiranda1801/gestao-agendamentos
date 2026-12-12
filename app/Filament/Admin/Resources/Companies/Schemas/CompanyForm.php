<?php

namespace App\Filament\Admin\Resources\Companies\Schemas;

use App\Enums\BillingInterval;
use App\Enums\CompanyModule;
use App\Enums\CompanyProfile;
use App\Enums\SubscriptionStatus;
use App\Models\Company;
use App\Services\AI\CompanyAIModelCatalog;
use App\Services\Company\CompanySubscriptionService;
use App\Support\CompanyDateTime;
use App\Support\LaunchPlans;
use Filament\Actions\Action;
use Filament\Forms\Components\CheckboxList;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Actions;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Unique;

class CompanyForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make('Dados da empresa')
                    ->schema([
                        TextInput::make('name')
                            ->label('Nome')
                            ->required()
                            ->maxLength(255)
                            ->live(onBlur: true)
                            ->afterStateUpdated(function (?string $state, callable $set, string $operation): void {
                                if ($operation !== 'create') {
                                    return;
                                }

                                $set('slug', Str::slug($state ?? ''));
                            }),
                        Select::make('business_profile')
                            ->label('Perfil do negócio')
                            ->options(CompanyProfile::options())
                            ->default(CompanyProfile::Custom->value)
                            ->helperText(fn (Get $get): string => CompanyProfile::tryFrom((string) ($get('business_profile') ?? 'custom'))?->description() ?? '')
                            ->live()
                            ->afterStateUpdated(function (?string $state, Set $set): void {
                                $profile = CompanyProfile::tryFrom((string) $state);

                                if ($profile !== null) {
                                    $set('enabled_modules', collect($profile->defaultModules())->map(fn (CompanyModule $module) => $module->value)->all());
                                }
                            }),
                        TextInput::make('slug')
                            ->label('Slug')
                            ->required()
                            ->maxLength(255)
                            ->alphaDash()
                            ->unique(
                                table: Company::class,
                                column: 'slug',
                                ignoreRecord: true,
                                modifyRuleUsing: fn (Unique $rule) => $rule,
                            ),
                        TextInput::make('document')
                            ->label('Documento')
                            ->maxLength(255),
                        TextInput::make('phone')
                            ->label('Telefone')
                            ->tel()
                            ->maxLength(255),
                        TextInput::make('email')
                            ->label('E-mail')
                            ->email()
                            ->maxLength(255),
                        TextInput::make('timezone')
                            ->label('Fuso horário')
                            ->default(CompanyDateTime::DEFAULT_TIMEZONE)
                            ->helperText('Informe um identificador de fuso, como America/Sao_Paulo.')
                            ->required()
                            ->rules(['timezone:all_with_bc'])
                            ->maxLength(255),
                        Toggle::make('is_active')
                            ->label('Empresa ativa')
                            ->default(true),
                    ])
                    ->columns(2),
                Section::make('Módulos')
                    ->schema([
                        Actions::make([
                            Action::make('presetEssential')
                                ->label('Essencial')
                                ->color('gray')
                                ->action(fn (Set $set) => self::applyPreset($set, 'essential')),
                            Action::make('presetProfessional')
                                ->label('Profissional')
                                ->color('gray')
                                ->action(fn (Set $set) => self::applyPreset($set, 'professional')),
                            Action::make('presetComplete')
                                ->label('Completo')
                                ->color('gray')
                                ->action(fn (Set $set) => self::applyPreset($set, 'complete')),
                        ]),
                        CheckboxList::make('enabled_modules')
                            ->label('Recursos ativados')
                            ->options(CompanyModule::options())
                            ->descriptions(collect(CompanyModule::cases())
                                ->mapWithKeys(fn (CompanyModule $module) => [$module->value => $module->description()])
                                ->all())
                            ->columns(1)
                            ->required()
                            ->live()
                            ->default([CompanyModule::Scheduling->value])
                            ->helperText('O perfil ou os atalhos preenchem uma sugestão. O valor é a soma dos módulos no ciclo.')
                            ->bulkToggleable(),
                    ]),
                Section::make('Transcrição de Áudio')
                    ->description('OpenRouter · A franquia é compartilhada entre os dois canais e renova no primeiro dia do mês no fuso da empresa.')
                    ->visible(fn (Get $get): bool => in_array(CompanyModule::AudioTranscription->value, $get('enabled_modules') ?? [], true))
                    ->columns(2)
                    ->schema([
                        Select::make('audio_key_source')
                            ->label('Quem paga as transcrições?')
                            ->options(['company' => 'Empresa · chave própria', 'platform' => 'Plataforma · usar meus créditos'])
                            ->default('company')->required()->live()
                            ->helperText(fn (Get $get): string => $get('audio_key_source') === 'platform'
                                ? (filled(config('services.openrouter.api_key')) ? 'A plataforma pagará cada transcrição.' : 'Chave da plataforma ausente. Configure OPENROUTER_API_KEY no servidor.')
                                : 'Se a chave da empresa falhar, os créditos da plataforma ficam protegidos.'),
                        Select::make('audio_model')
                            ->label('Modelo de transcrição')
                            ->options(function (?Company $record): array {
                                $models = app(CompanyAIModelCatalog::class)->audioModels();
                                if (filled($record?->audio_model)) {
                                    $models[$record->audio_model] ??= $record->audio_model.' (salvo)';
                                }

                                return $models;
                            })
                            ->afterStateHydrated(fn (Select $component, ?string $state) => $component->state($state ?: config('services.openrouter.audio_model')))
                            ->default(fn () => config('services.openrouter.audio_model'))
                            ->searchable()->required(),
                        TextInput::make('audio_api_key')
                            ->label('Chave OpenRouter exclusiva para áudio da empresa')
                            ->password()->autocomplete('new-password')->maxLength(512)
                            ->visible(fn (Get $get): bool => $get('audio_key_source') === 'company')
                            ->helperText(function (?Company $record): string {
                                if (filled($record?->getRawOriginal('audio_api_key'))) {
                                    return 'Chave exclusiva já salva. Deixe em branco para mantê-la.';
                                }

                                return $record?->schedulingSetting()->where('ai_provider', 'openrouter')->whereNotNull('ai_api_key')->exists()
                                    ? 'A empresa já tem OpenRouter. Deixe em branco para reutilizar a chave de atendimento.'
                                    : 'Sem chave própria disponível. Informe a chave ou configure OpenRouter no atendimento da empresa.';
                            })
                            ->dehydrated(fn ($state): bool => filled($state))
                            ->columnSpanFull(),
                        Toggle::make('clear_audio_key')
                            ->label('Remover chave exclusiva e voltar à chave de atendimento da empresa')
                            ->visible(fn (Get $get, ?Company $record): bool => $get('audio_key_source') === 'company' && filled($record?->getRawOriginal('audio_api_key')))
                            ->columnSpanFull(),
                        Actions::make([
                            Action::make('audioBasic')->label('Básico · 100 min')->color('gray')
                                ->action(fn (Set $set) => $set('audio_monthly_minutes', 100)),
                            Action::make('audioProfessional')->label('Profissional · 300 min')->color('gray')
                                ->action(fn (Set $set) => $set('audio_monthly_minutes', 300)),
                            Action::make('audioAdvanced')->label('Avançado · 1.000 min')->color('gray')
                                ->action(fn (Set $set) => $set('audio_monthly_minutes', 1000)),
                        ])->columnSpanFull(),
                        TextInput::make('audio_max_seconds')->label('Duração máxima de cada áudio (segundos)')
                            ->integer()->minValue(1)->maxValue((int) config('services.whatsapp_audio.max_seconds'))
                            ->default(min(180, (int) config('services.whatsapp_audio.max_seconds')))->required(),
                        TextInput::make('audio_monthly_minutes')->label('Franquia mensal (minutos)')
                            ->integer()->minValue(1)->maxValue(1000000)->default(300)->required()
                            ->helperText('Escolha um atalho ou digite o limite. Esta seleção não gera cobrança.'),
                        Toggle::make('audio_whatsapp')->label('Áudio no WhatsApp')->default(true)
                            ->helperText('Requer WhatsApp e atendimento ativo.'),
                        Toggle::make('audio_assistant')->label('Microfone no Assistente IA')->default(true)
                            ->helperText('Requer o módulo Assistente IA.'),
                        Toggle::make('audio_alerts')->label('Avisar administradores ao atingir 80% e 100%')
                            ->default(true)->columnSpanFull(),
                    ]),
                Section::make('Assinatura')
                    ->schema([
                        Placeholder::make('promotional_plan')
                            ->label('Plano promocional')
                            ->visible(fn (?Company $record): bool => LaunchPlans::isLaunchPlan($record?->subscription_plan))
                            ->content(fn (?Company $record): string => LaunchPlans::name($record?->subscription_plan).' — '.app(CompanySubscriptionService::class)->formatReais($record?->subscription_price_cents).'/mês — condição registrada no cadastro'),
                        Select::make('subscription_status')
                            ->label('Status da assinatura')
                            ->options(SubscriptionStatus::options())
                            ->default(SubscriptionStatus::Trial->value)
                            ->required()
                            ->native(false)
                            ->live(),
                        DateTimePicker::make('trial_ends_at')
                            ->label('Trial até')
                            ->native(false)
                            ->default(fn (): ?\Illuminate\Support\Carbon => now()->addDays(7))
                            ->visible(fn (Get $get): bool => $get('subscription_status') === SubscriptionStatus::Trial->value),
                        Select::make('billing_interval')
                            ->label('Ciclo')
                            ->options(BillingInterval::options())
                            ->native(false)
                            ->live()
                            ->helperText('Obrigatório para registrar pagamento.'),
                        Placeholder::make('catalog_total')
                            ->label('Total do ciclo (catálogo)')
                            ->content(function (Get $get): string {
                                $interval = BillingInterval::tryFrom((string) ($get('billing_interval') ?? ''));

                                if ($interval === null) {
                                    return 'Escolha o ciclo para ver o valor.';
                                }

                                $cents = app(CompanySubscriptionService::class)->quoteCents(
                                    $get('enabled_modules') ?? [],
                                    $interval,
                                );

                                return app(CompanySubscriptionService::class)->formatReais($cents);
                            }),
                        DateTimePicker::make('current_period_end')
                            ->label('Vigente até')
                            ->native(false)
                            ->visible(fn (Get $get): bool => $get('subscription_status') === SubscriptionStatus::Active->value),
                        Placeholder::make('quoted_snapshot')
                            ->label('Valor vigente (snapshot)')
                            ->content(function (?Company $record): string {
                                if ($record === null) {
                                    return '—';
                                }

                                return app(CompanySubscriptionService::class)->formatReais($record->quoted_price_cents);
                            }),
                    ])
                    ->columns(2),
            ]);
    }

    protected static function applyPreset(Set $set, string $preset): void
    {
        $set(
            'enabled_modules',
            collect(CompanyModule::billingPreset($preset))
                ->map(fn (CompanyModule $module) => $module->value)
                ->all(),
        );
    }
}
