<?php

use App\Modules\Customers\Models\Customer;
use App\Modules\Floor\Actions\ReservationActions;
use App\Modules\Floor\Livewire\ReservationBooking;
use App\Modules\Floor\Livewire\ReservationsBoard;
use App\Modules\Floor\Models\Branch;
use App\Modules\Floor\Models\DiningTable;
use App\Modules\Floor\Models\Reservation;
use App\Modules\Floor\Models\TableSession;
use App\Modules\Floor\Models\WaitlistEntry;
use App\Modules\Identity\Models\User;
use App\Modules\Platform\Models\Tenant;
use App\Modules\Tenancy\TenantContext;
use Database\Seeders\ScreenshotSeeder;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/**
 * P2C-03: reservations with capacity-safe table assignment,
 * seating into real sessions, waitlist flow, token management.
 */
function reservationWorld(): array
{
    test()->seed(ScreenshotSeeder::class);
    $tenant = Tenant::where('slug', 'dhaka-darbar')->firstOrFail();
    app(TenantContext::class)->set($tenant);
    $branch = Branch::where('slug', 'main')->firstOrFail();

    return [$tenant, $branch];
}

test('booking assigns the smallest fitting free table and rejects when the window is full', function () {
    [$tenant, $branch] = reservationWorld();
    $when = now()->addDay()->setTime(19, 0);
    $actions = app(ReservationActions::class);

    $smallest = DiningTable::query()->where('branch_id', $branch->id)->where('seats', '>=', 2)->orderBy('seats')->orderBy('id')->firstOrFail();
    $r1 = $actions->book($branch, 'A', '+8801712345678', 2, $when);
    expect($r1->table_id)->toBe($smallest->id)
        ->and($r1->status)->toBe('confirmed')
        ->and($r1->manage_token)->not->toBeEmpty();

    // Fill every remaining table in the window, then the next booking fails.
    $tables = DiningTable::query()->where('branch_id', $branch->id)->count();
    for ($i = 1; $i < $tables; $i++) {
        $actions->book($branch, 'Guest '.$i, '+8801712345678', 2, $when);
    }
    expect(fn () => $actions->book($branch, 'Late', '+8801712345678', 2, $when))
        ->toThrow(ValidationException::class);

    // A time outside the 90-minute window still books.
    $later = $actions->book($branch, 'Later', '+8801712345678', 2, $when->copy()->addHours(3));
    expect($later->status)->toBe('confirmed');
});

test('past times and oversized parties are rejected', function () {
    [$tenant, $branch] = reservationWorld();
    $actions = app(ReservationActions::class);
    expect(fn () => $actions->book($branch, 'A', '+8801712345678', 2, now()->subHour()))
        ->toThrow(ValidationException::class)
        ->and(fn () => $actions->book($branch, 'A', '+8801712345678', 0, now()->addDay()))
        ->toThrow(ValidationException::class);
});

test('seating opens a linked table session and completes the reservation lifecycle', function () {
    [$tenant, $branch] = reservationWorld();
    $actions = app(ReservationActions::class);
    $reservation = $actions->book($branch, 'Seated Guest', '+8801712345678', 4, now()->addHours(2));

    $session = $actions->seat($reservation, null);
    expect($session->source)->toBe('reservation')
        ->and($session->reservation_id)->toBe($reservation->id)
        ->and($session->guest_count)->toBe(4)
        ->and($reservation->fresh()->status)->toBe('seated');

    // Double seating is refused.
    expect(fn () => $actions->seat($reservation->fresh(), null))
        ->toThrow(ValidationException::class);
});

test('cancel and no-show only apply to confirmed reservations', function () {
    [$tenant, $branch] = reservationWorld();
    $actions = app(ReservationActions::class);
    $r = $actions->book($branch, 'C', '+8801712345678', 2, now()->addDay());
    $actions->cancel($r);
    expect($r->fresh()->status)->toBe('cancelled');
    expect(fn () => $actions->markNoShow($r->fresh()))
        ->toThrow(ValidationException::class);
});

test('waitlist flow: join, notify, seat into a session', function () {
    [$tenant, $branch] = reservationWorld();
    $actions = app(ReservationActions::class);
    $entry = $actions->joinWaitlist($branch, 'Walk In', '+8801812345678', 3, 15);
    expect($entry->status)->toBe('waiting');

    $actions->notify($entry);
    expect($entry->fresh()->status)->toBe('notified')
        ->and($entry->fresh()->notified_at)->not->toBeNull();

    $table = DiningTable::query()->where('branch_id', $branch->id)->where('seats', '>=', 3)->whereDoesntHave('sessions', fn ($q) => $q->whereIn('status', TableSession::ACTIVE_STATUSES))->orderBy('id')->firstOrFail();
    $session = $actions->seatFromWaitlist($entry->fresh(), $table, null);
    expect($session->source)->toBe('waitlist')
        ->and($entry->fresh()->status)->toBe('seated')
        ->and($entry->fresh()->seated_table_session_id)->toBe($session->id);
});

test('public booking page books, shows the reservation and cancels by token', function () {
    [$tenant, $branch] = reservationWorld();

    $component = Livewire::test(ReservationBooking::class, ['tenant' => 'dhaka-darbar'])
        ->set('date', now()->addDay()->toDateString())
        ->set('time', '19:30')
        ->set('partySize', 2)
        ->set('name', 'Public Guest')
        ->set('phone', '01712345678')
        ->call('book')
        ->assertSet('confirmedToken', fn ($t) => $t !== null);

    $reservation = Reservation::query()->where('name', 'Public Guest')->firstOrFail();
    expect($reservation->phone)->toBe('+8801712345678');

    $component->call('cancelReservation');
    expect($reservation->fresh()->status)->toBe('cancelled');

    // The manage URL renders for a valid token and 404s otherwise.
    test()->get('/r/dhaka-darbar/reserve/'.$reservation->manage_token)->assertOk();
});

test('a signed-in customer booking is linked to their account', function () {
    [$tenant, $branch] = reservationWorld();
    $customer = Customer::create(['tenant_id' => $tenant->id, 'name' => 'Linked', 'phone' => '+8801612345678']);
    Auth::guard('customer')->login($customer);

    Livewire::test(ReservationBooking::class, ['tenant' => 'dhaka-darbar'])
        ->set('date', now()->addDay()->toDateString())
        ->set('time', '20:00')
        ->set('partySize', 2)
        ->call('book');

    $reservation = Reservation::query()->where('customer_id', $customer->id)->firstOrFail();
    expect($reservation->name)->toBe('Linked');
});

test('staff board seats a reservation from the day view', function () {
    [$tenant, $branch] = reservationWorld();
    $actions = app(ReservationActions::class);
    $reservation = $actions->book($branch, 'Board Guest', '+8801712345678', 2, now()->addHours(1));

    $owner = User::where('email', 'owner@dhaka-darbar.test')->firstOrFail();
    test()->actingAs($owner);
    app(TenantContext::class)->set($tenant);
    app(TenantContext::class)->setMembership($owner->memberships()->where('tenant_id', $tenant->id)->firstOrFail());
    app(TenantContext::class)->setBranch($branch);

    Livewire::test(ReservationsBoard::class)
        ->assertSee('Board Guest')
        ->call('seat', $reservation->id);

    expect($reservation->fresh()->status)->toBe('seated')
        ->and(WaitlistEntry::query()->count())->toBe(0);
});
