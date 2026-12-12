<?php

namespace App\Providers\Filament;

use App\Filament\Admin\Pages\Auth\Login;
use App\Filament\Admin\Pages\Dashboard;
use App\Http\Middleware\AuthenticateAdminPanel;
use App\Http\Middleware\EnsureNotSegmentHost;
use App\Support\Branding;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\NavigationGroup;
use Filament\Navigation\NavigationItem;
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
use Illuminate\View\Middleware\ShareErrorsFromSession;

class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id('admin')
            ->path('admin')
            ->login(Login::class)
            ->databaseNotifications()
            ->viteTheme('resources/css/filament/admin/theme.css')
            ->maxContentWidth(Width::Full)
            ->sidebarWidth('14rem')
            ->collapsedSidebarWidth('4rem')
            ->sidebarCollapsibleOnDesktop()
            ->brandName('IM Soluções Digitais')
            ->brandLogo(asset('images/agendaqui-login-logo.png'))
            ->brandLogoHeight(Branding::logoHeight())
            ->favicon(Branding::faviconUrl())
            ->colors([
                'primary' => Color::Blue,
            ])
            ->assets([
                Css::make('panel-fixes', resource_path('css/filament-panel-fixes.css')),
            ])
            ->renderHook(PanelsRenderHook::SCRIPTS_AFTER, fn (): string => view('filament.hooks.notification-fallback')->render())
            ->renderHook(PanelsRenderHook::SIDEBAR_NAV_START, fn (): string => view('filament.app.navigation.menu-search')->render())
            ->discoverResources(in: app_path('Filament/Admin/Resources'), for: 'App\Filament\Admin\Resources')
            ->discoverPages(in: app_path('Filament/Admin/Pages'), for: 'App\Filament\Admin\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Admin/Widgets'), for: 'App\Filament\Admin\Widgets')
            ->widgets([
                AccountWidget::class,
            ])
            ->middleware([
                EnsureNotSegmentHost::class,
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
                AuthenticateAdminPanel::class,
            ])
            ->navigationGroups([
                NavigationGroup::make('Produtos e preços')->icon(Heroicon::OutlinedCube)->collapsed(),
                NavigationGroup::make('Operação')->icon(Heroicon::OutlinedWrenchScrewdriver)->collapsed(),
            ])
            ->navigationItems([
                NavigationItem::make('Horizon')
                    ->group('Operação')
                    ->icon('heroicon-o-queue-list')
                    ->url('/horizon')
                    ->openUrlInNewTab()
                    ->sort(9),
            ]);
    }
}
