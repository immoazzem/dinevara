<?php

namespace App\Providers\Filament;

use App\Modules\Platform\Models\Tenant;
use App\Modules\Tenancy\Http\Middleware\SyncFilamentTenantContext;
use Filament\Http\Middleware\Authenticate;
use Filament\Http\Middleware\AuthenticateSession;
use Filament\Http\Middleware\DisableBladeIconComponents;
use Filament\Http\Middleware\DispatchServingFilamentEvent;
use Filament\Pages\Dashboard;
use Filament\Panel;
use Filament\PanelProvider;
use Filament\Support\Colors\Color;
use Filament\Widgets\AccountWidget;
use Illuminate\Cookie\Middleware\AddQueuedCookiesToResponse;
use Illuminate\Cookie\Middleware\EncryptCookies;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Routing\Middleware\SubstituteBindings;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\View\Middleware\ShareErrorsFromSession;

/**
 * Tenant administration panel: tenant-aware (Filament tenancy on Tenant).
 * Resources live in their owning modules.
 */
class AdminPanelProvider extends PanelProvider
{
    public function panel(Panel $panel): Panel
    {
        return $panel
            ->default()
            ->id('admin')
            ->path('admin')
            ->login()
            ->tenant(Tenant::class)
            ->colors([
                'primary' => Color::Blue,
            ])
            ->discoverResources(in: app_path('Modules/Menu/Filament/Resources'), for: 'App\Modules\Menu\Filament\Resources')
            ->discoverResources(in: app_path('Modules/Floor/Filament/Resources'), for: 'App\Modules\Floor\Filament\Resources')
            ->discoverResources(in: app_path('Modules/Identity/Filament/Resources'), for: 'App\Modules\Identity\Filament\Resources')
            ->discoverResources(in: app_path('Modules/Tenancy/Filament/Resources'), for: 'App\Modules\Tenancy\Filament\Resources')
            ->discoverResources(in: app_path('Modules/Cms/Filament/Resources'), for: 'App\Modules\Cms\Filament\Resources')
            ->discoverResources(in: app_path('Modules/Ordering/Filament/Resources'), for: 'App\Modules\Ordering\Filament\Resources')
            ->discoverResources(in: app_path('Modules/Customers/Filament/Resources'), for: 'App\Modules\Customers\Filament\Resources')
            ->pages([
                Dashboard::class,
            ])
            ->widgets([
                AccountWidget::class,
            ])
            ->middleware([
                DisableBladeIconComponents::class,
                EncryptCookies::class,
                AddQueuedCookiesToResponse::class,
                StartSession::class,
                ShareErrorsFromSession::class,
                PreventRequestForgery::class,
                AuthenticateSession::class,
                SubstituteBindings::class,
                DispatchServingFilamentEvent::class,
            ])
            ->authMiddleware([
                Authenticate::class,
                SyncFilamentTenantContext::class,
            ]);
    }
}
