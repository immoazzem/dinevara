<?php

use App\Modules\Billing\Models\Invoice;
use App\Modules\Cms\Http\PublicSiteController;
use App\Modules\Customers\Livewire\CustomerAccount;
use App\Modules\Customers\Livewire\CustomerAuth;
use App\Modules\Floor\Livewire\FloorPlan;
use App\Modules\Floor\Livewire\ReservationBooking;
use App\Modules\Floor\Livewire\ReservationsBoard;
use App\Modules\Floor\Models\Branch;
use App\Modules\Identity\Livewire\Login;
use App\Modules\Identity\Livewire\PinSwitch;
use App\Modules\Identity\RolePermissions;
use App\Modules\Kitchen\Livewire\KitchenDisplay;
use App\Modules\Kitchen\Models\KitchenTicket;
use App\Modules\Ordering\Livewire\OnlineOrder;
use App\Modules\Ordering\Livewire\OnlineOrdersBoard;
use App\Modules\Ordering\Livewire\OnlineTracking;
use App\Modules\Ordering\Livewire\QrMenu;
use App\Modules\Ordering\Livewire\QrTracking;
use App\Modules\Platform\Livewire\ReportsDashboard;
use App\Modules\Pos\Livewire\PosScreen;
use App\Modules\Tenancy\Livewire\TenantSwitcher;
use App\Modules\Tenancy\TenantContext;
use App\Support\RedisHealthCheck;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

Route::get('/', function () {
    return view('welcome');
});

Route::get('/health', function (RedisHealthCheck $redis) {
    $database = true;

    try {
        DB::connection()->getPdo();
    } catch (Throwable) {
        $database = false;
    }

    return response()->json([
        'app' => 'dinevara',
        'database' => $database,
        'redis' => $redis->healthy(),
    ], $database ? 200 : 503);
});

Route::get('/login', Login::class)->name('login')->middleware('guest');

// Public restaurant website (Phase 2A): Bengali-first, live POS menu.
Route::prefix('r/{tenant}')->name('public.')->group(function () {
    Route::get('/', [PublicSiteController::class, 'home'])->name('home');
    Route::get('/menu', [PublicSiteController::class, 'menuPage'])->name('menu');
    Route::get('/menu/{product}', [PublicSiteController::class, 'item'])->name('item');

    // Customer accounts (Phase 2C): phone-first OTP login.
    Route::get('/login', CustomerAuth::class)->name('login')->middleware('throttle:30,1');
    Route::get('/account', CustomerAccount::class)->name('account');

    // Online pickup/delivery ordering (Phase 2C).
    Route::get('/order', OnlineOrder::class)->name('order');
    Route::get('/order/{token}', OnlineTracking::class)->name('order-tracking')->middleware('throttle:120,1');

    // Reservations (Phase 2C): public booking + manage by token.
    Route::get('/reserve', ReservationBooking::class)->name('reserve');
    Route::get('/reserve/{token}', ReservationBooking::class)->name('reserve-manage')->middleware('throttle:60,1');
});

// QR table ordering (Phase 2B): signed, table-bound guest links.
Route::get('/t/{tenant}/{table}', QrMenu::class)->name('qr.menu')->middleware('throttle:60,1');
Route::get('/t/{tenant}/{table}/orders/{order}', QrTracking::class)->name('qr.tracking')->middleware('throttle:180,1');

Route::post('/logout', function (Request $request) {
    Auth::logout();
    $request->session()->invalidate();
    $request->session()->regenerateToken();

    return redirect()->route('login');
})->name('logout')->middleware('auth');

Route::middleware(['auth', 'tenant.resolve', 'tenant.member'])->group(function () {
    Route::get('/tenant/dashboard', function (TenantContext $context) {
        return response()->json([
            'tenant' => $context->get()?->slug,
            'branches' => Branch::query()->pluck('slug'),
        ]);
    });

    Route::get('/staff', function (TenantContext $context) {
        $membership = $context->membership();

        return response()->json([
            'tenant' => $context->get()?->slug,
            'acting_role' => $membership?->role,
            'acting_branch' => $context->branch()?->slug,
            'branches' => Branch::query()->pluck('slug'),
            'abilities' => $membership ? RolePermissions::abilitiesFor($membership->role) : [],
        ]);
    })->name('staff.dashboard');

    Route::get('/staff/pin-switch', PinSwitch::class)->name('staff.pin-switch');
    Route::get('/staff/switch-tenant', TenantSwitcher::class)->name('staff.switch-tenant');

    // Capability surfaces demonstrating the role matrix. Each is guarded by
    // the matching gate; Phase 1+ replaces these JSON stubs with real UI.
    $capabilities = [
        'settings' => 'tenant.settings.view',
        'team' => 'staff.view',
        'menu' => 'menu.view',
        'pos' => 'order.place',
        'kitchen' => 'kitchen.view',
        'billing' => 'billing.view',
        'reports' => 'reports.view',
    ];

    foreach ($capabilities as $path => $ability) {
        Route::get("/staff/{$path}", fn () => response()->json(['surface' => $path, 'ability' => $ability]))
            ->middleware("can:{$ability}")
            ->name("staff.{$path}");
    }

    Route::get('/staff/branches/{branch}/pos', function (Branch $branch) {
        return response()->json(['surface' => 'branch-pos', 'branch' => $branch->slug]);
    })->middleware('can:order.place')->name('staff.branch-pos');

    // Phase 1 real surfaces.
    Route::get('/staff/kitchen-display', KitchenDisplay::class)
        ->middleware('can:kitchen.view')
        ->name('staff.kitchen.display');
    Route::get('/staff/pos-screen', PosScreen::class)
        ->middleware('can:order.place')
        ->name('staff.pos.screen');
    Route::get('/staff/floor-plan', FloorPlan::class)
        ->middleware('can:order.place')
        ->name('staff.floor.plan');
    Route::get('/staff/online-orders', OnlineOrdersBoard::class)
        ->middleware('can:order.place')
        ->name('staff.online.orders');
    Route::get('/staff/reservations', ReservationsBoard::class)
        ->middleware('can:order.place')
        ->name('staff.reservations');
    Route::get('/staff/reports', ReportsDashboard::class)
        ->middleware('can:reports.view')
        ->name('staff.reports');
    Route::get('/print/receipt/{invoice}', function (Invoice $invoice, TenantContext $context) {
        abort_unless($invoice->tenant_id === $context->get()?->id, 404);

        return view('print.receipt', ['invoice' => $invoice->load('lines', 'allocations.payment')]);
    })->middleware('can:billing.view')->name('print.receipt');
    Route::get('/print/kot/{ticket}', function (KitchenTicket $ticket, TenantContext $context) {
        abort_unless($ticket->tenant_id === $context->get()?->id, 404);

        return view('print.kot', ['ticket' => $ticket->load('items.orderItem.modifiers', 'tableSession.table')]);
    })->middleware('can:kitchen.view')->name('print.kot');
});
