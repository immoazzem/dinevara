<?php

namespace App\Providers;

use App\Modules\Cms\Models\Media;
use App\Modules\Cms\Models\SiteContent;
use App\Modules\Cms\Policies\MediaPolicy;
use App\Modules\Cms\Policies\SiteContentPolicy;
use App\Modules\Customers\LogOtpSender;
use App\Modules\Customers\Models\Review;
use App\Modules\Customers\OtpSender;
use App\Modules\Customers\Policies\ReviewPolicy;
use App\Modules\Customers\UnconfiguredOtpSender;
use App\Modules\Floor\Models\Branch;
use App\Modules\Floor\Policies\BranchPolicy;
use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Identity\Models\User;
use App\Modules\Identity\Policies\TenantMembershipPolicy;
use App\Modules\Identity\RolePermissions;
use App\Modules\Menu\Models\Category;
use App\Modules\Menu\Models\Product;
use App\Modules\Menu\Policies\CategoryPolicy;
use App\Modules\Menu\Policies\ProductPolicy;
use App\Modules\Ordering\Models\DeliveryZone;
use App\Modules\Ordering\Policies\DeliveryZonePolicy;
use App\Modules\Platform\Models\Tenant;
use App\Modules\Platform\Policies\TenantPolicy;
use App\Modules\Pos\Livewire\CashPanel;
use App\Modules\Tenancy\Models\TenantSetting;
use App\Modules\Tenancy\Policies\TenantSettingPolicy;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Livewire\Livewire;

class AppServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Scoped: a fresh tenant context per request / queue job.
        $this->app->scoped(TenantContext::class);

        // Customer OTP delivery (P2C-01): the log sender is a
        // development aid only. In production the binding fails
        // closed until a real SMS gateway replaces it, so OTP
        // codes can never end up in production logs.
        $this->app->bind(OtpSender::class, $this->app->isProduction() ? UnconfiguredOtpSender::class : LogOtpSender::class);
    }

    public function boot(): void
    {
        Livewire::component('pos.cash-panel', CashPanel::class);

        // QR guest identity for realtime channel auth (P2B-03): a
        // transient user exists only while the browser session holds a
        // verified QR table binding. The channel callback still checks
        // the binding against the specific table session.
        Auth::viaRequest('qr-guest', function ($request) {
            $hasBinding = collect($request->session()->all())
                ->keys()
                ->contains(fn ($key) => str_starts_with((string) $key, 'qr_guest:'));

            return $hasBinding ? new User(['name' => 'QR guest']) : null;
        });

        // Livewire update requests must resolve tenant context (and the
        // acting membership) or Gate checks on staff components fail
        // with 403 after the first interaction.
        Livewire::setUpdateRoute(function ($handle) {
            return Route::post('/livewire/update', $handle)
                ->middleware(['web', 'tenant.resolve']);
        });

        Gate::policy(Tenant::class, TenantPolicy::class);
        Gate::policy(Branch::class, BranchPolicy::class);
        Gate::policy(TenantMembership::class, TenantMembershipPolicy::class);
        Gate::policy(TenantSetting::class, TenantSettingPolicy::class);
        Gate::policy(Category::class, CategoryPolicy::class);
        Gate::policy(Product::class, ProductPolicy::class);
        Gate::policy(SiteContent::class, SiteContentPolicy::class);
        Gate::policy(Media::class, MediaPolicy::class);
        Gate::policy(DeliveryZone::class, DeliveryZonePolicy::class);
        Gate::policy(Review::class, ReviewPolicy::class);

        foreach (array_keys(RolePermissions::MATRIX) as $ability) {
            Gate::define($ability, function (User $user) use ($ability) {
                if ($user->is_platform_admin) {
                    return true;
                }

                // Resolve the membership for THIS user in the
                // current tenant; never lend another user's
                // membership from the context.
                $context = app(TenantContext::class);
                $membership = $context->membership();
                if ($membership === null || $membership->user_id !== $user->id) {
                    $membership = $user->memberships()
                        ->where('tenant_id', $context->id())
                        ->first();
                }

                return RolePermissions::allows($membership, $ability);
            });
        }
    }
}
