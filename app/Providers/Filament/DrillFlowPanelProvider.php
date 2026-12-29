<?php

namespace App\Providers\Filament;

use App\Filament\DrillFlow\Pages\Dashboard;
use App\Http\Middleware\EnsureDrillFlowEnabled;
use App\Http\Middleware\RestrictDrillFlowShieldAccess;
use App\Models\DrillFlow\Consumable;
use App\Models\DrillFlow\Contractor;
use App\Models\DrillFlow\DfDrillHole;
use App\Models\DrillFlow\Machine;
use App\Models\DrillFlow\ShiftReport;
use App\Policies\DrillFlow\ConsumablePolicy;
use App\Policies\DrillFlow\ContractorPolicy;
use App\Policies\DrillFlow\DfDrillHolePolicy;
use App\Policies\DrillFlow\MachinePolicy;
use App\Policies\DrillFlow\ShiftReportPolicy;
use BezhanSalleh\FilamentShield\FilamentShieldPlugin;
use Filament\Facades\Filament;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\View\PanelsRenderHook;
use Filament\Widgets\AccountWidget;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\VerifyCsrfToken;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\Gate;
use Illuminate\View\Middleware\ShareErrorsFromSession;

class DrillFlowPanelProvider extends PanelProvider
{
    public function boot(): void
    {
        Gate::policy(Contractor::class, ContractorPolicy::class);
        Gate::policy(Machine::class, MachinePolicy::class);
        Gate::policy(DfDrillHole::class, DfDrillHolePolicy::class);
        Gate::policy(Consumable::class, ConsumablePolicy::class);
        Gate::policy(ShiftReport::class, ShiftReportPolicy::class);
    }

    public function panel(Panel $panel): Panel
    {
        return $panel
            ->id('drillflow')
            ->path('drillflow')
            ->brandName('DrillFlow')
            ->login(\App\Filament\Pages\Auth\Login::class)
            ->profile(\App\Filament\Pages\Auth\EditProfile::class, isSimple: false)
            ->databaseNotifications()
            ->databaseNotificationsPolling('30s')
            ->colors([
                'primary' => Color::Sky,
            ])
            ->discoverResources(in: app_path('Filament/DrillFlow/Resources'), for: 'App\\Filament\\DrillFlow\\Resources')
            ->discoverPages(in: app_path('Filament/DrillFlow/Pages'), for: 'App\\Filament\\DrillFlow\\Pages')
            ->pages([
                Dashboard::class,
            ])
            ->discoverWidgets(in: app_path('Filament/DrillFlow/Widgets'), for: 'App\\Filament\\DrillFlow\\Widgets')
            ->widgets([
                AccountWidget::class,
            ])
            ->middleware([
                EnsureDrillFlowEnabled::class,
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                AuthenticateSession::class,
                ShareErrorsFromSession::class,
                VerifyCsrfToken::class,
                SubstituteBindings::class,
                DisableBladeIconComponents::class,
                DispatchServingFilamentEvent::class,
            ])
            ->plugins([
                FilamentShieldPlugin::make()
                    ->navigationGroup('Administración y Seguridad')
                    ->navigationSort(99)
                    ->registerNavigation(fn (): bool => auth()->user()?->hasRole(config('filament-shield.super_admin.name', 'super_admin')) ?? false),
            ])
            ->authMiddleware([
                Authenticate::class,
                RestrictDrillFlowShieldAccess::class,
            ])
            ->renderHook(
                PanelsRenderHook::USER_MENU_BEFORE,
                fn (): string => (
                    Filament::getCurrentOrDefaultPanel()?->getId() === 'drillflow'
                    && auth()->user()?->canAccessCoreFlow()
                )
                    ? Blade::render(
                        '<x-filament::button tag="a" :href="$url" color="warning" size="sm" icon="heroicon-m-arrows-right-left" outlined>Ir a CoreFlow</x-filament::button>',
                        ['url' => url('/admin')],
                    )
                    : '',
            )
            ->sidebarCollapsibleOnDesktop();
    }
}
