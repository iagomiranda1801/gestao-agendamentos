<?php

namespace App\Filament\App\Pages;

use App\Enums\CompanyModule;
use App\Enums\CompanyPermission;
use App\Enums\Weekday;
use App\Enums\WhatsAppAutomationType;
use App\Filament\App\Concerns\RequiresCompanyModule;
use App\Filament\Forms\Components\AIModelSelect;
use App\Models\Company;
use App\Policies\CompanySchedulingSettingPolicy;
use App\Services\AI\CompanyAIModelCatalog;
use App\Services\Scheduling\CompanyBusinessHoursService;
use App\Services\Scheduling\CompanySchedulingSettingService;
use App\Services\Tattoo\TattooStudioInfo;
use App\Services\WhatsApp\Automations\WhatsAppAutomationService;
use App\Services\WhatsApp\CompanyWhatsAppInstanceService;
use App\Support\Segment;
use BackedEnum;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Repeater;
use Filament\Forms\Components\Select;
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
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Illuminate\Validation\ValidationException;
use Throwable;
use UnitEnum;

class SchedulingSettingsPage extends Page
{
    use RequiresCompanyModule;

    protected static ?string $slug = 'configuracoes-agenda';

    protected static ?string $navigationLabel = 'Configurações da agenda';

    protected static ?string $title = 'Configurações da agenda';

    protected static string|UnitEnum|null $navigationGroup = 'Configurações';

    protected static ?int $navigationSort = 1;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedCog6Tooth;

    /**
     * @var array<string, mixed>|null
     */
    public ?array $data = [];

    public static function canAccess(): bool
    {
        if (! static::tenantHasRequiredModule()) {
            return false;
        }

        $user = auth()->user();

        return $user !== null && (new CompanySchedulingSettingPolicy)->viewAny($user);
    }

    public function mount(): void
    {
        abort_unless(static::canAccess(), 403);

        /** @var Company $company */
        $company = Filament::getTenant();

        $setting = app(CompanySchedulingSettingService::class)->getOrCreate($company);
        $hours = app(CompanyBusinessHoursService::class)->getWeeklyHours($company);
        $automations = app(WhatsAppAutomationService::class)->ensureDefaults($company);
        $reminder = $automations[WhatsAppAutomationType::Reminder->value];
        $afterSales = $automations[WhatsAppAutomationType::AfterSales->value];

        $this->form->fill([
            'slot_interval_minutes' => $setting->slot_interval_minutes,
            'calendar_start_time' => substr((string) $setting->calendar_start_time, 0, 5),
            'calendar_end_time' => substr((string) $setting->calendar_end_time, 0, 5),
            'week_starts_on' => $setting->week_starts_on,
            'default_calendar_view' => $setting->default_calendar_view,
            'allow_employee_self_view' => $setting->allow_employee_self_view,
            'retention_min_days' => $setting->retention_min_days ?: 20,
            'public_booking_enabled' => $setting->public_booking_enabled,
            'online_auto_confirm' => $setting->online_auto_confirm,
            'require_email_for_online_booking' => $setting->require_email_for_online_booking,
            'allow_public_cancellation' => $setting->allow_public_cancellation,
            'allow_public_reschedule' => $setting->allow_public_reschedule,
            'allow_professional_selection' => $setting->allow_professional_selection,
            'allow_no_professional_preference' => $setting->allow_no_professional_preference,
            'show_service_price' => $setting->show_service_price,
            'show_service_duration' => $setting->show_service_duration,
            'minimum_advance_minutes' => $setting->minimum_advance_minutes,
            'maximum_advance_days' => $setting->maximum_advance_days,
            'cancellation_minimum_advance_minutes' => $setting->cancellation_minimum_advance_minutes,
            'reschedule_minimum_advance_minutes' => $setting->reschedule_minimum_advance_minutes,
            'booking_page_title' => $setting->booking_page_title,
            'booking_page_description' => $setting->booking_page_description,
            'booking_confirmation_message' => $setting->booking_confirmation_message,
            'booking_primary_color' => $setting->booking_primary_color,
            'privacy_notice' => $setting->privacy_notice,
            'booking_terms' => $setting->booking_terms,
            'whatsapp_notifications_enabled' => $setting->whatsapp_notifications_enabled,
            'whatsapp_bot_enabled' => $setting->whatsapp_bot_enabled,
            'tattoo_ai_enabled' => $setting->tattoo_ai_enabled,
            'tattoo_custom_flow_enabled' => $setting->tattoo_custom_flow_enabled,
            'tattoo_ai_prompt' => $setting->tattoo_ai_prompt,
            'tattoo_artist_name' => $setting->tattoo_artist_name,
            'tattoo_artist_notify_phone' => $setting->tattoo_artist_notify_phone,
            'tattoo_fixed_deposit_amount' => $setting->tattoo_fixed_deposit_amount,
            'tattoo_self_service_min_hours' => $setting->tattoo_self_service_min_hours,
            'tattoo_cancel_deposit_policy' => $setting->tattoo_cancel_deposit_policy ?: 'reter',
            'tattoo_refund_cutoff_hours' => $setting->tattoo_refund_cutoff_hours,
            'tattoo_aftercare_message' => $setting->tattoo_aftercare_message ?: TattooStudioInfo::DEFAULT_AFTERCARE,
            'tattoo_studio_address' => $setting->tattoo_studio_address,
            'tattoo_address_message' => $setting->tattoo_address_message ?: TattooStudioInfo::DEFAULT_ADDRESS,
            'ai_provider' => $setting->ai_provider,
            'ai_model' => $setting->ai_model,
            'ai_model_manual' => false,
            'ai_model_identifier' => $setting->ai_model,
            'ai_api_key' => '',
            'ai_clear_key' => false,
            'beauty_ai_enabled' => $setting->beauty_ai_enabled,
            'beauty_ai_prompt' => $setting->beauty_ai_prompt,
            'whatsapp_instance' => $setting->whatsapp_instance,
            'whatsapp_sender_phone' => $setting->whatsapp_sender_phone,
            'whatsapp_confirmation_template' => $setting->whatsapp_confirmation_template,
            'notify_professional_by_email' => $setting->notify_professional_by_email,
            'notify_professional_by_whatsapp' => $setting->notify_professional_by_whatsapp,
            'reminder_enabled' => $reminder->is_enabled,
            'reminder_delay_value' => $reminder->delay_value,
            'reminder_template' => $reminder->message_template,
            'reminder_quiet_hours_start' => substr((string) $reminder->quiet_hours_start, 0, 5),
            'reminder_quiet_hours_end' => substr((string) $reminder->quiet_hours_end, 0, 5),
            'after_sales_enabled' => $afterSales->is_enabled,
            'after_sales_template' => $afterSales->message_template,
            'business_hours' => $hours !== [] ? $hours : [
                [
                    'weekday' => 1,
                    'start_time' => '08:00',
                    'end_time' => '18:00',
                    'is_active' => true,
                ],
            ],
        ]);
    }

    public function save(): void
    {
        /** @var Company $company */
        $company = Filament::getTenant();

        $data = $this->form->getState();
        if ($this->data['ai_model_manual'] ?? false) {
            $data['ai_model'] = trim((string) ($this->data['ai_model_identifier'] ?? ''));
        }
        $setting = app(CompanySchedulingSettingService::class)->getOrCreate($company);
        $newKey = trim((string) ($data['ai_api_key'] ?? ''));
        $clearKey = (bool) ($data['ai_clear_key'] ?? false);
        unset($data['ai_clear_key']);
        if ($clearKey) {
            $data['ai_api_key'] = null;
            $data['ai_provider'] = null;
            $data['ai_model'] = null;
        } elseif ($newKey === '') {
            unset($data['ai_api_key']);
        } else {
            $data['ai_api_key'] = $newKey;
        }
        if (($data['ai_provider'] ?? null) !== $setting->ai_provider && $newKey === ''
            && ($data['ai_provider'] ?? null) !== null) {
            throw ValidationException::withMessages(['data.ai_api_key' => 'Ao trocar o provedor, informe uma chave desse provedor.']);
        }

        $businessHours = $data['business_hours'] ?? [];
        unset($data['business_hours']);

        $automationPayload = [
            'reminder' => [
                'is_enabled' => (bool) ($data['reminder_enabled'] ?? false),
                'delay_value' => 24,
                'message_template' => $data['reminder_template'] ?? '',
                'quiet_hours_start' => $data['reminder_quiet_hours_start'] ?? '08:00',
                'quiet_hours_end' => $data['reminder_quiet_hours_end'] ?? '20:00',
            ],
            'after_sales' => [
                'is_enabled' => (bool) ($data['after_sales_enabled'] ?? false),
                'message_template' => $data['after_sales_template'] ?? '',
                'quiet_hours_start' => $data['reminder_quiet_hours_start'] ?? '08:00',
                'quiet_hours_end' => $data['reminder_quiet_hours_end'] ?? '20:00',
            ],
        ];

        unset(
            $data['reminder_enabled'],
            $data['reminder_delay_value'],
            $data['reminder_template'],
            $data['reminder_quiet_hours_start'],
            $data['reminder_quiet_hours_end'],
            $data['after_sales_enabled'],
            $data['after_sales_template'],
        );

        app(CompanySchedulingSettingService::class)->update($company, $data);
        app(CompanyBusinessHoursService::class)->replaceWeeklyHours($company, $businessHours);
        app(WhatsAppAutomationService::class)->update($company, WhatsAppAutomationType::Reminder, $automationPayload['reminder']);
        app(WhatsAppAutomationService::class)->update($company, WhatsAppAutomationType::AfterSales, $automationPayload['after_sales']);

        Notification::make()
            ->success()
            ->title('Configurações salvas')
            ->send();
    }

    /** @return array<string, string> */
    public function aiModelOptions(string $search = '', bool $refresh = false): array
    {
        abort_unless(static::canAccess(), 403);
        $company = Filament::getTenant();
        $setting = app(CompanySchedulingSettingService::class)->getOrCreate($company);
        abort_unless((new CompanySchedulingSettingPolicy)->update(auth()->user(), $setting), 403);

        $provider = (string) ($this->data['ai_provider'] ?? '');
        $key = trim((string) ($this->data['ai_api_key'] ?? ''));
        if ($this->data['ai_clear_key'] ?? false) {
            $this->notifyModelCatalogError('Desmarque Remover chave salva para consultar os modelos.');

            return [];
        }
        if ($key === '' && $provider === $setting->ai_provider) {
            $key = (string) $setting->ai_api_key;
        }

        try {
            $options = app(CompanyAIModelCatalog::class)->models($company->id, $provider, $key, $refresh);
        } catch (\RuntimeException $exception) {
            $this->notifyModelCatalogError($exception->getMessage());

            return [];
        }

        if ($options === []) {
            $this->notifyModelCatalogError('Nenhum modelo de texto foi encontrado. Você pode informar o modelo manualmente.');
        } elseif ($refresh) {
            Notification::make()->success()->title('Lista de modelos atualizada')->send();
        }

        $current = $this->data['ai_model'] ?? null;
        if (is_string($current) && filled($current) && ! isset($options[$current])) {
            $options[$current] = $current.' (modelo configurado; ausente no catálogo)';
        }
        $search = mb_strtolower(mb_substr($search, 0, 120));

        return array_slice(array_filter($options, fn (string $label, string $id): bool => $search === '' || str_contains(mb_strtolower($label.' '.$id), $search), ARRAY_FILTER_USE_BOTH), 0, 100, true);
    }

    private function notifyModelCatalogError(string $message): void
    {
        Notification::make()->warning()->title('Não foi possível carregar os modelos')->body($message)->send();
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
                Section::make('Configurações gerais')
                    ->schema([
                        Select::make('slot_interval_minutes')
                            ->label('Intervalo dos horários')
                            ->options(CompanySchedulingSettingService::slotIntervalOptions())
                            ->required()
                            ->native(false),
                        TimePicker::make('calendar_start_time')
                            ->label('Início visual do calendário')
                            ->seconds(false)
                            ->required(),
                        TimePicker::make('calendar_end_time')
                            ->label('Fim visual do calendário')
                            ->seconds(false)
                            ->required(),
                        Select::make('week_starts_on')
                            ->label('Primeiro dia da semana')
                            ->options(Weekday::options())
                            ->required()
                            ->native(false),
                        Select::make('default_calendar_view')
                            ->label('Visualização padrão')
                            ->options([
                                'timeGridWeek' => 'Semana',
                                'dayGridMonth' => 'Mês',
                                'timeGridDay' => 'Dia',
                                'listWeek' => 'Lista',
                            ])
                            ->required()
                            ->native(false),
                        Toggle::make('allow_employee_self_view')
                            ->label('Permitir colaborador visualizar a própria agenda')
                            ->default(true),
                        TextInput::make('retention_min_days')
                            ->label('Mínimo de dias para cliente sumido')
                            ->helperText('O ritmo de cada cliente é a média de dias entre as visitas, com esse mínimo. Padrão: 20 dias.')
                            ->numeric()
                            ->minValue(7)
                            ->maxValue(365)
                            ->required()
                            ->default(20),
                    ])
                    ->columns(2),
                Section::make('Horários de funcionamento')
                    ->schema([
                        Repeater::make('business_hours')
                            ->label('Faixas de horário')
                            ->schema([
                                Select::make('weekday')
                                    ->label('Dia da semana')
                                    ->options(Weekday::options())
                                    ->required()
                                    ->native(false),
                                TimePicker::make('start_time')
                                    ->label('Hora inicial')
                                    ->seconds(false)
                                    ->required(),
                                TimePicker::make('end_time')
                                    ->label('Hora final')
                                    ->seconds(false)
                                    ->required(),
                                Toggle::make('is_active')
                                    ->label('Ativo')
                                    ->default(true),
                            ])
                            ->columns(4)
                            ->addActionLabel('Adicionar faixa')
                            ->columnSpanFull(),
                    ]),
                Section::make('Link público de agendamento')
                    ->schema([
                        Placeholder::make('public_booking_url')
                            ->label('Link público de agendamento')
                            ->content(function (): string {
                                /** @var Company $company */
                                $company = Filament::getTenant();

                                return Segment::route($company, 'public.booking.show', ['company' => $company->slug]);
                            }),
                    ])
                    ->visible(function (): bool {
                        /** @var Company $company */
                        $company = Filament::getTenant();

                        return (bool) ($company->schedulingSetting?->public_booking_enabled ?? false);
                    }),
                Section::make('Agendamento online')
                    ->schema([
                        Toggle::make('public_booking_enabled')
                            ->label('Habilitar agendamento online')
                            ->live(),
                        Toggle::make('online_auto_confirm')
                            ->label('Confirmar automaticamente')
                            ->default(false),
                        Toggle::make('require_email_for_online_booking')
                            ->label('Exigir e-mail'),
                        Toggle::make('allow_professional_selection')
                            ->label('Permitir escolha do profissional')
                            ->default(true),
                        Toggle::make('allow_no_professional_preference')
                            ->label('Permitir “Sem preferência”')
                            ->default(false),
                        Toggle::make('allow_public_cancellation')
                            ->label('Permitir cancelamento pelo cliente')
                            ->default(true),
                        Toggle::make('allow_public_reschedule')
                            ->label('Permitir remarcação pelo cliente')
                            ->default(true),
                        Toggle::make('show_service_price')
                            ->label('Mostrar preço')
                            ->default(true),
                        Toggle::make('show_service_duration')
                            ->label('Mostrar duração')
                            ->default(true),
                        TextInput::make('minimum_advance_minutes')
                            ->label('Antecedência mínima (minutos)')
                            ->numeric()
                            ->minValue(0)
                            ->required(),
                        TextInput::make('maximum_advance_days')
                            ->label('Máximo de dias futuros')
                            ->numeric()
                            ->minValue(1)
                            ->maxValue(365)
                            ->required(),
                        TextInput::make('cancellation_minimum_advance_minutes')
                            ->label('Prazo mínimo para cancelamento (minutos)')
                            ->numeric()
                            ->minValue(0)
                            ->required(),
                        TextInput::make('reschedule_minimum_advance_minutes')
                            ->label('Prazo mínimo para remarcação (minutos)')
                            ->numeric()
                            ->minValue(0)
                            ->required(),
                        TextInput::make('booking_page_title')
                            ->label('Título da página')
                            ->maxLength(120),
                        Textarea::make('booking_page_description')
                            ->label('Descrição da página')
                            ->rows(3)
                            ->maxLength(2000),
                        Textarea::make('booking_confirmation_message')
                            ->label('Mensagem de confirmação')
                            ->rows(3)
                            ->maxLength(2000),
                        TextInput::make('booking_primary_color')
                            ->label('Cor principal')
                            ->placeholder('#2563eb')
                            ->maxLength(7),
                        Textarea::make('privacy_notice')
                            ->label('Aviso de privacidade')
                            ->rows(4)
                            ->maxLength(5000),
                        Textarea::make('booking_terms')
                            ->label('Termos do agendamento')
                            ->rows(4)
                            ->maxLength(5000),
                    ])
                    ->columns(2)
                    ->visible(fn (): bool => (new CompanySchedulingSettingPolicy)->update(
                        auth()->user(),
                        app(CompanySchedulingSettingService::class)->getOrCreate(Filament::getTenant()),
                    )),
                Section::make('WhatsApp (Evolution API)')
                    ->description('Use uma instância Evolution da empresa ou a instância padrão configurada no servidor. Esse número é o remetente das confirmações.')
                    ->schema([
                        Toggle::make('whatsapp_notifications_enabled')
                            ->label('Enviar confirmação no WhatsApp')
                            ->helperText('Requer EVOLUTION_API_URL e EVOLUTION_API_KEY no servidor. A instância abaixo sobrescreve EVOLUTION_INSTANCE.')
                            ->live(),
                        TextInput::make('whatsapp_instance')
                            ->label('Instância Evolution')
                            ->helperText('Opcional quando EVOLUTION_INSTANCE está configurada no servidor.')
                            ->required(fn (Get $get): bool => (bool) $get('whatsapp_notifications_enabled') && blank(config('services.evolution.instance')))
                            ->maxLength(120),
                        TextInput::make('whatsapp_sender_phone')
                            ->label('Número remetente (WhatsApp da empresa)')
                            ->helperText('Número conectado na instância (referência/controle no painel).')
                            ->tel()
                            ->mask('(99) 99999-9999')
                            ->required(fn (Get $get): bool => (bool) $get('whatsapp_notifications_enabled'))
                            ->maxLength(20),
                        Actions::make([
                            Action::make('configureInboundWebhook')
                                ->label('Configurar recebimento de mensagens')
                                ->requiresConfirmation()
                                ->modalDescription('Salve as configurações antes de continuar. A instância Evolution será configurada para enviar mensagens recebidas ao sistema.')
                                ->action(function (): void {
                                    /** @var Company $company */
                                    $company = Filament::getTenant();

                                    try {
                                        app(CompanyWhatsAppInstanceService::class)->configureInboundWebhookForCompany($company);

                                        Notification::make()->success()
                                            ->title('Recebimento de mensagens configurado')
                                            ->send();
                                    } catch (Throwable $exception) {
                                        report($exception);

                                        Notification::make()->danger()
                                            ->title('Não foi possível configurar o recebimento')
                                            ->body('Verifique a instância salva e a conexão com a Evolution.')
                                            ->send();
                                    }
                                }),
                        ])->columnSpanFull(),
                        Textarea::make('whatsapp_confirmation_template')
                            ->label('Modelo da mensagem')
                            ->helperText('Placeholders: {nome}, {servico}, {profissional}, {data}, {hora}, {codigo}, {link}, {empresa}, {placa}')
                            ->rows(6)
                            ->maxLength(4000)
                            ->columnSpanFull(),
                    ])
                    ->columns(2)
                    ->visible(fn (): bool => (new CompanySchedulingSettingPolicy)->update(
                        auth()->user(),
                        app(CompanySchedulingSettingService::class)->getOrCreate(Filament::getTenant()),
                    )),
                Section::make(fn (): string => Filament::getTenant()?->isTattooStudio() ? 'Bot de orçamentos no WhatsApp' : 'Bot de agendamento no WhatsApp')
                    ->description(fn (): string => Filament::getTenant()?->isTattooStudio()
                        ? 'Coleta descrição, local, tamanho e foto de referência para o tatuador preparar um orçamento. Requer a conexão WhatsApp da empresa.'
                        : 'Quando ativado, o próprio WhatsApp responde ao cliente com um menu numerado e cria o agendamento pelo chat. Requer agendamento online habilitado e a conexão WhatsApp da empresa conectada.')
                    ->schema([
                        Toggle::make('whatsapp_bot_enabled')
                            ->label(fn (): string => Filament::getTenant()?->isTattooStudio() ? 'Receber pedidos de orçamento pelo WhatsApp' : 'Atender agendamento pelo WhatsApp automaticamente')
                            ->helperText(fn (): string => Filament::getTenant()?->isTattooStudio()
                                ? 'O bot coleta os detalhes da tatuagem e encaminha o pedido para análise no painel.'
                                : 'Ao receber uma mensagem do cliente, o bot conduz o agendamento (serviço, profissional, data, horário e confirmação) sem sair do WhatsApp.')
                            ->columnSpanFull(),
                        Toggle::make('tattoo_ai_enabled')->label('Atendimento com IA')
                            ->helperText('Substitui o questionário do bot de tatuagem. Usa a chave de IA da empresa configurada abaixo.')
                            ->visible(fn (): bool => (bool) Filament::getTenant()?->isTattooStudio()),
                        Toggle::make('tattoo_custom_flow_enabled')
                            ->label('Menu e regras especiais de tatuagem')
                            ->helperText('Ativa o menu (orçamento, horário, finalizar, workshop, cuidados e endereço), uma tatuagem por tatuador ao dia e o retorno após quatro dias sem resposta.')
                            ->visible(fn (): bool => (bool) Filament::getTenant()?->isTattooStudio()),
                        Textarea::make('tattoo_ai_prompt')->label('Orientações adicionais para a IA')
                            ->maxLength(3000)->visible(fn (): bool => (bool) Filament::getTenant()?->isTattooStudio()),
                        TextInput::make('tattoo_artist_notify_phone')->label('WhatsApp pessoal do tatuador')
                            ->helperText('Número pessoal (diferente do WhatsApp do estúdio). Quando você digitar um orçamento à mão pro cliente, o sistema pergunta aqui se deve salvar.')
                            ->tel()->maxLength(32)->visible(fn (): bool => (bool) Filament::getTenant()?->isTattooStudio()),
                        TextInput::make('tattoo_fixed_deposit_amount')->label('Sinal fixo (R$)')
                            ->helperText('Usado quando o orçamento não diz o valor do sinal. Vazio: sem sinal padrão.')
                            ->numeric()->minValue(0)->maxValue(100000)->prefix('R$')
                            ->visible(fn (): bool => (bool) Filament::getTenant()?->isTattooStudio()),
                        TextInput::make('tattoo_self_service_min_hours')->label('Antecedência mínima para remarcar/cancelar sozinho (horas)')
                            ->helperText('Abaixo disso o cliente é passado para o tatuador. Vazio: sem limite.')
                            ->integer()->minValue(0)->maxValue(720)->suffix('h')
                            ->visible(fn (): bool => (bool) Filament::getTenant()?->isTattooStudio()),
                        Select::make('tattoo_cancel_deposit_policy')->label('Sinal quando o cliente cancela')
                            ->options(['reter' => 'Reter o sinal', 'reembolsar' => 'Reembolsar o sinal'])
                            ->default('reter')->selectablePlaceholder(false)
                            ->helperText('O reembolso não é automático: o tatuador recebe o aviso para devolver o PIX.')
                            ->visible(fn (): bool => (bool) Filament::getTenant()?->isTattooStudio()),
                        TextInput::make('tattoo_refund_cutoff_hours')->label('Reembolsar só se cancelar com pelo menos (horas)')
                            ->helperText('Vale quando a política é reembolsar. Vazio: sempre reembolsa.')
                            ->integer()->minValue(0)->maxValue(720)->suffix('h')
                            ->visible(fn (): bool => (bool) Filament::getTenant()?->isTattooStudio()),
                        TextInput::make('tattoo_artist_name')->label('Nome do tatuador que assume a conversa')
                            ->helperText('Ex.: Gustavo. Vazio: usa o único tatuador ativo ou "o tatuador".')
                            ->maxLength(100)->visible(fn (): bool => (bool) Filament::getTenant()?->isTattooStudio()),
                        Textarea::make('tattoo_aftercare_message')->label('Mensagem de cuidados com tatuagem já feita')
                            ->helperText('Enviada quando o cliente pergunta sobre cuidados/cicatrização (ou escolhe 5 no menu). Inflamação, pus, dor forte, alergia ou retoque vão direto para o tatuador.')
                            ->rows(7)->maxLength(3000)->visible(fn (): bool => (bool) Filament::getTenant()?->isTattooStudio()),
                        TextInput::make('tattoo_studio_address')->label('Endereço do estúdio')
                            ->helperText('Vazio: a IA avisa o tatuador para mandar o endereço.')
                            ->maxLength(500)->visible(fn (): bool => (bool) Filament::getTenant()?->isTattooStudio()),
                        Textarea::make('tattoo_address_message')->label('Mensagem do endereço')
                            ->helperText('Use {endereco} e {empresa}.')
                            ->rows(3)->maxLength(1000)->visible(fn (): bool => (bool) Filament::getTenant()?->isTattooStudio()),
                        Toggle::make('beauty_ai_enabled')->label('Atendimento com IA')
                            ->helperText('A IA conversa com a cliente, mostra horários livres reais e marca o agendamento. Usa a chave de IA da empresa configurada abaixo.')
                            ->visible(fn (): bool => (bool) Filament::getTenant()?->isSalon()),
                        Textarea::make('beauty_ai_prompt')->label('Informações e orientações para a IA')
                            ->helperText('Ex.: endereço, estacionamento, formas de pagamento e cuidados antes do procedimento. A IA só responde dúvidas com base no que estiver aqui; o resto ela passa para a equipe.')
                            ->maxLength(3000)->visible(fn (): bool => (bool) Filament::getTenant()?->isSalon()),
                        Select::make('ai_provider')->label('Provedor de IA')
                            ->options(['gemini' => 'Gemini', 'openai' => 'OpenAI', 'openrouter' => 'OpenRouter'])
                            ->live()
                            ->afterStateUpdated(function (Set $set): void {
                                $set('ai_model', null);
                                $set('ai_model_identifier', null);
                            })
                            ->helperText('O consumo será feito na conta vinculada à chave informada.'),
                        TextInput::make('ai_api_key')->label('Chave de API da empresa')
                            ->password()->maxLength(500)
                            ->live(onBlur: true)
                            ->helperText('Deixe vazio para manter a chave salva. Ela não é exibida novamente.'),
                        Toggle::make('ai_model_manual')->label('Informar modelo manualmente')
                            ->live()->dehydrated(false)
                            ->afterStateUpdated(function (Get $get, Set $set, bool $state): void {
                                if ($state) {
                                    $set('ai_model_identifier', $get('ai_model'));
                                } else {
                                    $set('ai_model', $get('ai_model_identifier'));
                                }
                            }),
                        AIModelSelect::make('ai_model')->label('Modelo')
                            ->native(false)->searchable()->dynamicOptions()
                            ->getSearchResultsUsing(fn (string $search): array => $this->aiModelOptions($search))
                            ->getOptionLabelUsing(fn ($value): ?string => filled($value) ? (string) $value : null)
                            ->placeholder('Selecione um modelo de IA')
                            ->loadingMessage('Carregando modelos do provedor…')
                            ->searchingMessage('Buscando modelos…')
                            ->noOptionsMessage('Nenhum modelo disponível. Atualize a lista ou use o preenchimento manual.')
                            ->noSearchResultsMessage('Nenhum modelo encontrado para esta busca.')
                            ->helperText('A lista não garante saldo nem suporte a imagens e PDFs. Você também pode informar o modelo manualmente.')
                            ->visible(fn (Get $get): bool => ! $get('ai_model_manual'))
                            ->disabled(fn (Get $get): bool => blank($get('ai_provider')) || (bool) $get('ai_clear_key')),
                        TextInput::make('ai_model_identifier')->label('Identificador do modelo')
                            ->placeholder('Ex.: gemini-2.5-flash, gpt-4.1-mini, openai/gpt-4.1-mini')
                            ->maxLength(120)->dehydrated(false)
                            ->visible(fn (Get $get): bool => (bool) $get('ai_model_manual')),
                        Actions::make([
                            Action::make('refreshAIModels')->label('Atualizar modelos')
                                ->action(fn () => $this->aiModelOptions(refresh: true)),
                        ])->visible(fn (Get $get): bool => ! $get('ai_model_manual')),
                        Toggle::make('ai_clear_key')->label('Remover chave salva')
                            ->live()
                            ->helperText('Desative o atendimento com IA antes de remover a chave.'),
                    ])
                    ->columns(1)
                    ->visible(fn (): bool => (new CompanySchedulingSettingPolicy)->update(
                        auth()->user(),
                        app(CompanySchedulingSettingService::class)->getOrCreate(Filament::getTenant()),
                    )),
                Section::make('Lembrete e pós-venda no WhatsApp')
                    ->description('Envia dois avisos: cerca de 24 e 12 horas antes, inclusive à noite. O agradecimento sai na conclusão do atendimento. Exige confirmação WhatsApp ligada. Reconquista fica em Marketing.')
                    ->schema([
                        Toggle::make('reminder_enabled')
                            ->label('Enviar avisos 24 e 12 horas antes do horário')
                            ->live(),
                        TimePicker::make('reminder_quiet_hours_start')
                            ->label('Pós-venda: não enviar antes das')
                            ->seconds(false)
                            ->required(),
                        TimePicker::make('reminder_quiet_hours_end')
                            ->label('Pós-venda: não enviar depois das')
                            ->seconds(false)
                            ->required(),
                        Textarea::make('reminder_template')
                            ->label('Modelo do lembrete')
                            ->helperText('Placeholders: {nome}, {servico}, {data}, {hora}, {codigo}, {link}, {empresa}, {placa}')
                            ->rows(6)
                            ->maxLength(4000)
                            ->columnSpanFull(),
                        Toggle::make('after_sales_enabled')
                            ->label('Enviar agradecimento após o atendimento')
                            ->helperText('Envia na hora em que o atendimento é concluído.')
                            ->live(),
                        Textarea::make('after_sales_template')
                            ->label('Modelo do pós-venda')
                            ->helperText('Texto neutro (obrigado + link). Promoções devem ir para reconquista, com aceite.')
                            ->rows(5)
                            ->maxLength(4000)
                            ->columnSpanFull(),
                    ])
                    ->columns(2)
                    ->visible(fn (): bool => (new CompanySchedulingSettingPolicy)->update(
                        auth()->user(),
                        app(CompanySchedulingSettingService::class)->getOrCreate(Filament::getTenant()),
                    )),
                Section::make('Avisos ao profissional')
                    ->description('Notifica diretamente o profissional responsável quando houver criação, confirmação, remarcação ou cancelamento.')
                    ->schema([
                        Toggle::make('notify_professional_by_email')
                            ->label('Avisar o profissional por e-mail')
                            ->helperText('Usa o e-mail do cadastro do profissional e, se estiver vazio, o e-mail do usuário vinculado.')
                            ->default(true),
                        Toggle::make('notify_professional_by_whatsapp')
                            ->label('Avisar o profissional por WhatsApp')
                            ->helperText('Requer telefone no cadastro do profissional e as notificações da Evolution API habilitadas.')
                            ->default(true),
                    ])
                    ->columns(2)
                    ->visible(fn (): bool => (new CompanySchedulingSettingPolicy)->update(
                        auth()->user(),
                        app(CompanySchedulingSettingService::class)->getOrCreate(Filament::getTenant()),
                    )),
            ]);
    }

    /**
     * @return array<Action>
     */
    protected function getHeaderActions(): array
    {
        /** @var Company $company */
        $company = Filament::getTenant();
        $publicUrl = Segment::route($company, 'public.booking.show', ['company' => $company->slug]);

        return [
            Action::make('copyPublicLink')
                ->label('Copiar link')
                ->icon('heroicon-o-link')
                ->visible(fn (): bool => $company->schedulingSetting?->public_booking_enabled ?? false)
                ->action(function () use ($publicUrl): void {
                    $this->js('navigator.clipboard.writeText('.json_encode($publicUrl).')');

                    Notification::make()
                        ->success()
                        ->title('Link copiado!')
                        ->send();
                }),
            Action::make('openPublicPage')
                ->label('Abrir página pública')
                ->icon('heroicon-o-arrow-top-right-on-square')
                ->url($publicUrl, shouldOpenInNewTab: true)
                ->visible(fn (): bool => $company->schedulingSetting?->public_booking_enabled ?? false),
        ];
    }

    /**
     * @return array<Action>
     */
    protected function getFormActions(): array
    {
        return [
            Action::make('save')
                ->label('Salvar configurações')
                ->submit('save'),
        ];
    }

    public function content(Schema $schema): Schema
    {
        return $schema
            ->components([
                Form::make([EmbeddedSchema::make('form')])
                    ->id('scheduling-settings-form')
                    ->livewireSubmitHandler('save')
                    ->footer([
                        Actions::make($this->getFormActions()),
                    ]),
            ]);
    }

    protected static function requiredPermission(): CompanyPermission
    {
        return CompanyPermission::ManageSchedulingSettings;
    }

    protected static function requiredCompanyModule(): CompanyModule
    {
        return CompanyModule::Scheduling;
    }
}
