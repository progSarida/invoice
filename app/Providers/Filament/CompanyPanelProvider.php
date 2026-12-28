<?php

namespace App\Providers\Filament;

use App\Filament\Pages\Tenancy\EditCompanyProfile;
use App\Filament\Panels\MenuTreePanel;
use App\Http\Middleware\EnsureUserCanAccessPanel;
use App\Http\Middleware\SetSpatieTenant;
use App\Http\Middleware\CheckDbSession;
use BezhanSalleh\FilamentShield\Middleware\SyncShieldTenant;
use BezhanSalleh\FilamentShield\FilamentShieldPlugin;
use App\Models\Company;
use Filament\Facades\Filament;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Navigation\MenuItem;
use Filament\Navigation\NavigationBuilder;
use Filament\Navigation\NavigationGroup;
use Filament\Pages;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;
use Filament\Widgets;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Auth;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class CompanyPanelProvider extends PanelProvider
{
    // pannello con getUrl() corretto per il menù ad albero: senza, '/company' non porta a nessuna azienda [Ticket 301]
    public function register(): void
    {
        Filament::registerPanel(
            fn (): Panel => $this->panel(MenuTreePanel::make()),
        );
    }

    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id('company')
            ->path('company')
            ->profile() // Opzionale: abilita la pagina del profilo
            ->tenant(Company::class)
            ->tenantProfile(EditCompanyProfile::class)
            // ->tenantProfile(Auth::user() && !Auth::user()->is_admin ? EditCompanyProfile::class : null)
            ->colors([
                'primary' => Color::Amber,
            ])
            ->discoverResources(in: app_path('Filament/Company/Resources'), for: 'App\\Filament\\Company\\Resources')
            ->navigationGroups([
                NavigationGroup::make('Fatturazione attiva'),
                NavigationGroup::make('Fatturazione passiva'),
                NavigationGroup::make('Prima nota'),
                NavigationGroup::make('Costi di notifica'),
                NavigationGroup::make('Polizze'),
                NavigationGroup::make('Generale'),
                NavigationGroup::make('Tabelle'),
            ])
            ->discoverPages(in: app_path('Filament/Company/Pages'), for: 'App\\Filament\\Company\\Pages')
            ->pages([
                Pages\Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/Company/Widgets'), for: 'App\\Filament\\Company\\Widgets')
            ->widgets([
                Widgets\AccountWidget::class,
            ])
            ->middleware([
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                CheckDbSession::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                // EnsureUserCanAccessPanel::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            // ->plugins([
            //     FilamentShieldPlugin::make(),
            // ])
            ->tenantMiddleware([
                SyncShieldTenant::class,
            ])
            ->databaseNotifications()
            ->databaseNotificationsPolling(5)
            ->authMiddleware([
                Authenticate::class,
            ])
            ->userMenuItems([
                MenuItem::make()
                    ->label('Passa ad amministratore')
                    // ->visible(fn (): bool => Auth::user()->is_admin)
                    ->visible(fn (): bool => Auth::user()->hasAdminAccess())
                    ->url('/admin')
                    ->icon('ri-admin-fill'),
                MenuItem::make()
                    ->label('Pannello Utente')
                    ->url(config('services.sso.user_dashboard'))
                    ->icon('heroicon-o-cog-6-tooth')
                    ->openUrlInNewTab(),
                'logout'=>MenuItem::make()
                    ->label('Vai al Portale')
                    ->icon('heroicon-o-arrow-left-start-on-rectangle'),
            ])
            ->renderHook(
                PanelsRenderHook::TOPBAR_END,
                fn (): string => view('filament.topbar.ticket-button')->render()
            )
            ->renderHook(
                PanelsRenderHook::STYLES_AFTER,
                fn (): string => view('filament.styles.compact-repeater')->render()
            )
            // tabelle compatte in tutte le resource: caratteri e spaziature ridotti [Ticket 271]
            ->renderHook(
                PanelsRenderHook::STYLES_AFTER,
                fn (): string => view('filament.styles.compact-table')->render()
            )
            // Menù ad albero [Ticket 301]: la navigazione di Filament resta vuota e la barra laterale mostra
            // l'albero di 'Organizza menù' (menu_nodes); i navigationGroups sopra servono ancora per le pagine non collocate
            ->navigation(fn (NavigationBuilder $builder): NavigationBuilder => $builder)
            ->renderHook(
                PanelsRenderHook::SIDEBAR_NAV_END,
                fn (): string => view('filament.navigation.menu-tree')->render()
            )
            ->globalSearchKeyBindings(['f9']);
    }
}
