<?php

namespace App\Providers\Filament;

use App\Filament\App\Pages\Auth\Login as AppLogin;
use App\Filament\App\Pages\Dashboard;
use App\Filament\App\Support\WorkspaceNavigation;
use App\Http\Controllers\TranscribeAssistantAudioController;
use App\Http\Middleware\EnsureCompanySubscriptionIsActive;
use App\Http\Middleware\EnsureNotSegmentHost;
use App\Http\Middleware\EnsureSegmentHost;
use App\Http\Middleware\RedirectToSegmentPanel;
use App\Models\Company;
use App\Support\Branding;
use App\Support\Segment;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationGroup;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Assets\Css;
use Filament\Support\Colors\Color;
use Filament\Support\Enums\Width;
use Filament\Support\Icons\Heroicon;
use Filament\View\PanelsRenderHook;
use Filament\Widgets\AccountWidget;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Route;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AppPanelProvider extends PanelProvider
{
    protected function panelId(): string
    {
        return 'app';
    }

    protected function panelPath(): string
    {
        return 'app';
    }

    protected function panelDomain(): ?string
    {
        return null;
    }

    public function panel(Panel $panel): Panel
    {
        if (WorkspaceNavigation::usesCompactMenu($this->panelId())) {
            $panel->renderHook(PanelsRenderHook::SIDEBAR_NAV_START, fn (): string => view('filament.app.navigation.menu-search')->render());
        }

        return $panel
            ->id($this->panelId())
            ->path($this->panelPath())
            ->domain($this->panelDomain())
            ->login(AppLogin::class)
            ->viteTheme('resources/css/filament/app/theme.css')
            ->maxContentWidth(Width::Full)
            ->sidebarWidth('14rem')
            ->collapsedSidebarWidth('4rem')
            ->sidebarCollapsibleOnDesktop()
            ->brandName(fn (): string => filament()->getTenant()?->name ?? Branding::name())
            ->brandLogo(function (): ?string {
                $tenant = filament()->getTenant();

                if ($tenant instanceof Company && filled($tenant->logo_path)) {
                    return $tenant->logoUrl();
                }

                if ($tenant === null) {
                    return Branding::logoUrl();
                }

                return null;
            })
            ->brandLogoHeight(Branding::logoHeight())
            ->favicon(Branding::faviconUrl())
            ->colors([
                'primary' => Color::Blue,
            ])
            ->assets([
                Css::make('panel-fixes', resource_path('css/filament-panel-fixes.css')),
            ])
            ->renderHook(PanelsRenderHook::HEAD_END, fn (): string => view('filament.hooks.segment-theme-tokens')->render())
            ->renderHook(PanelsRenderHook::HEAD_END, fn (): string => view('pwa.head', ['surface' => 'panel'])->render())
            ->renderHook(PanelsRenderHook::SCRIPTS_AFTER, fn (): string => view('filament.hooks.notification-fallback')->render())
            ->renderHook(PanelsRenderHook::AUTH_LOGIN_FORM_AFTER, fn (): string => view('filament.hooks.app-login-signup-link')->render())
            ->renderHook(PanelsRenderHook::BODY_START, fn (): string => request()->routeIs('filament.*.pages.dashboard', 'filament.*.pages.assinatura')
                ? ''
                : view('filament.hooks.trial-banner')->render())
            ->navigationGroups($this->workspaceNavigationGroups())
            ->collapsibleNavigationGroups()
            ->databaseNotifications()
            ->tenant(Company::class, slugAttribute: 'slug')
            ->tenantRoutePrefix('empresa')
            ->tenantMenu(false)
            ->discoverResources(in: app_path('Filament/App/Resources'), for: 'App\Filament\App\Resources')
            ->discoverPages(in: app_path('Filament/App/Pages'), for: 'App\Filament\App\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/App/Widgets'), for: 'App\Filament\App\Widgets')
            ->widgets([
                AccountWidget::class,
            ])
            ->middleware([
                ...($this->panelId() === 'app' ? [EnsureNotSegmentHost::class] : []),
                ...($this->panelId() === Segment::panelId('salon') ? [EnsureSegmentHost::class.':salon'] : []),
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
            ])
            ->authenticatedTenantRoutes(function (): void {
                Route::post('assistente-ia/audio', TranscribeAssistantAudioController::class)
                    ->middleware('throttle:15,1')->name('assistant.audio');
            })
            ->tenantMiddleware([
                RedirectToSegmentPanel::class,
                EnsureCompanySubscriptionIsActive::class,
            ], isPersistent: true);
    }

    /** @return array<NavigationGroup> */
    protected function workspaceNavigationGroups(): array
    {
        if (! WorkspaceNavigation::usesCompactMenu($this->panelId())) {
            return array_map(
                fn (string $label): NavigationGroup => NavigationGroup::make($label)->collapsed(),
                [
                    'Cadastros', 'Clínico', 'Agenda', 'Estoque', 'Financeiro', 'Caixa',
                    'Marketing', 'WhatsApp', 'Atendimento com IA', 'Pedidos', 'Relatórios', 'Configurações',
                ],
            );
        }

        return [
            'Agenda' => NavigationGroup::make('Gestão da agenda')->icon(Heroicon::OutlinedCalendarDays)->collapsed(),
            'Cadastros' => NavigationGroup::make('Cadastros')->icon(Heroicon::OutlinedIdentification)->collapsed(),
            'Clínico' => NavigationGroup::make('Clínico')->icon(Heroicon::OutlinedClipboardDocumentList)->collapsed(),
            'Pedidos' => NavigationGroup::make('Pedidos')->icon(Heroicon::OutlinedShoppingBag)->collapsed(),
            'Vendas' => NavigationGroup::make('Vendas')->icon(Heroicon::OutlinedShoppingCart)->collapsed(),
            'Estoque' => NavigationGroup::make('Estoque')->icon(Heroicon::OutlinedArchiveBox)->collapsed(),
            'Caixa' => NavigationGroup::make('Caixa')->icon(Heroicon::OutlinedBanknotes)->collapsed(),
            'Financeiro' => NavigationGroup::make('Financeiro')->icon(Heroicon::OutlinedCurrencyDollar)->collapsed(),
            'WhatsApp' => NavigationGroup::make('WhatsApp')->icon(Heroicon::OutlinedChatBubbleLeftRight)->collapsed(),
            'Atendimento com IA' => NavigationGroup::make('Atendimento com IA')->icon(Heroicon::OutlinedSparkles)->collapsed(),
            'Marketing' => NavigationGroup::make('Marketing')->icon(Heroicon::OutlinedMegaphone)->collapsed(),
            'Assistência técnica' => NavigationGroup::make('Assistência técnica')->icon(Heroicon::OutlinedWrenchScrewdriver)->collapsed(),
            'Relatórios' => NavigationGroup::make('Relatórios')->icon(Heroicon::OutlinedChartBar)->collapsed(),
            'Configurações' => NavigationGroup::make('Configurações')->icon(Heroicon::OutlinedCog6Tooth)->collapsed(),
        ];
    }
}
