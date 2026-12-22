<?php

namespace App\Modules\Floor\Livewire;

use App\Modules\Floor\Actions\ReservationActions;
use App\Modules\Floor\Models\Branch;
use App\Modules\Floor\Models\DiningTable;
use App\Modules\Floor\Models\Reservation;
use App\Modules\Floor\Models\TableSession;
use App\Modules\Floor\Models\WaitlistEntry;
use App\Modules\Identity\RolePermissions;
use App\Modules\Tenancy\TenantContext;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Staff reservations board (P2C-03): today's bookings, seating
 * into real table sessions, no-show handling, and the waitlist.
 */
#[Layout('layouts.staff-wide')]
class ReservationsBoard extends Component
{
    public string $notice = '';

    public string $walkinName = '';

    public string $walkinPhone = '';

    public int $walkinParty = 2;

    private function authorizeBoard(): Branch
    {
        $context = app(TenantContext::class);
        if (! RolePermissions::allows($context->membership(), 'floor.session')) {
            abort(403);
        }

        return $context->branch() ?? Branch::query()->where('slug', 'main')->firstOrFail();
    }

    public function seat(int $reservationId, ?int $tableId = null): void
    {
        $branch = $this->authorizeBoard();
        $reservation = Reservation::query()->where('branch_id', $branch->id)->findOrFail($reservationId);
        $table = $tableId !== null ? DiningTable::query()->where('branch_id', $branch->id)->findOrFail($tableId) : null;
        try {
            $session = app(ReservationActions::class)->seat($reservation, app(TenantContext::class)->membership(), $table);
            $this->notice = 'Seated '.$reservation->name.' — session #'.$session->id.' opened.';
        } catch (ValidationException $e) {
            $this->notice = collect($e->errors())->flatten()->first() ?? '';
        }
    }

    public function noShow(int $reservationId): void
    {
        $branch = $this->authorizeBoard();
        $reservation = Reservation::query()->where('branch_id', $branch->id)->findOrFail($reservationId);
        app(ReservationActions::class)->markNoShow($reservation);
        $this->notice = $reservation->name.' marked as no-show.';
    }

    public function cancel(int $reservationId): void
    {
        $branch = $this->authorizeBoard();
        $reservation = Reservation::query()->where('branch_id', $branch->id)->findOrFail($reservationId);
        app(ReservationActions::class)->cancel($reservation);
        $this->notice = 'Reservation for '.$reservation->name.' cancelled.';
    }

    public function addWalkin(): void
    {
        $branch = $this->authorizeBoard();
        if (trim($this->walkinName) === '' || trim($this->walkinPhone) === '') {
            $this->notice = 'Walk-in needs a name and phone.';

            return;
        }
        app(ReservationActions::class)->joinWaitlist($branch, trim($this->walkinName), trim($this->walkinPhone), $this->walkinParty);
        $this->walkinName = '';
        $this->walkinPhone = '';
        $this->notice = 'Added to the waitlist.';
    }

    public function notify(int $entryId): void
    {
        $branch = $this->authorizeBoard();
        $entry = WaitlistEntry::query()->where('branch_id', $branch->id)->findOrFail($entryId);
        app(ReservationActions::class)->notify($entry);
        $this->notice = 'Notified '.$entry->name.'.';
    }

    public function seatWaitlist(int $entryId, int $tableId): void
    {
        $branch = $this->authorizeBoard();
        $entry = WaitlistEntry::query()->where('branch_id', $branch->id)->findOrFail($entryId);
        $table = DiningTable::query()->where('branch_id', $branch->id)->findOrFail($tableId);
        try {
            $session = app(ReservationActions::class)->seatFromWaitlist($entry, $table, app(TenantContext::class)->membership());
            $this->notice = 'Seated '.$entry->name.' at '.$table->name.' — session #'.$session->id.'.';
        } catch (ValidationException $e) {
            $this->notice = collect($e->errors())->flatten()->first() ?? '';
        }
    }

    public function expire(int $entryId): void
    {
        $branch = $this->authorizeBoard();
        $entry = WaitlistEntry::query()->where('branch_id', $branch->id)->findOrFail($entryId);
        app(ReservationActions::class)->expire($entry);
        $this->notice = 'Waitlist entry for '.$entry->name.' expired.';
    }

    public function render()
    {
        $branch = $this->authorizeBoard();

        return view('livewire.floor.reservations-board', [
            'branch' => $branch,
            'reservations' => Reservation::query()
                ->where('branch_id', $branch->id)
                ->whereDate('reserved_for', today())
                ->with('table')
                ->orderBy('reserved_for')
                ->get(),
            'waitlist' => WaitlistEntry::query()
                ->where('branch_id', $branch->id)
                ->whereIn('status', ['waiting', 'notified'])
                ->orderBy('created_at')
                ->get(),
            'freeTables' => DiningTable::query()
                ->where('branch_id', $branch->id)
                ->whereDoesntHave('sessions', fn ($q) => $q->whereIn('status', TableSession::ACTIVE_STATUSES))
                ->orderBy('seats')
                ->get(),
        ]);
    }
}
