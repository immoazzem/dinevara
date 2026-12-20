<?php

namespace App\Modules\Floor\Actions;

use App\Modules\Customers\Models\Customer;
use App\Modules\Floor\Models\Branch;
use App\Modules\Floor\Models\DiningTable;
use App\Modules\Floor\Models\Reservation;
use App\Modules\Floor\Models\TableSession;
use App\Modules\Floor\Models\WaitlistEntry;
use App\Modules\Identity\Models\TenantMembership;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Reservations and waitlist (P2C-03). A booking holds capacity
 * for a 90-minute window: the summed party sizes of confirmed
 * reservations overlapping the window may not exceed the
 * branch's total seats, and the smallest table that fits the
 * party and is free in the window is assigned. Seating opens a
 * real table session linked to the reservation.
 */
class ReservationActions
{
    public const WINDOW_MINUTES = 90;

    public function __construct(private TableSessionActions $sessions) {}

    public function book(Branch $branch, string $name, string $phone, int $partySize, CarbonInterface $reservedFor, ?Customer $customer = null, ?string $notes = null): Reservation
    {
        if ($partySize < 1 || $partySize > 50) {
            throw ValidationException::withMessages(['party_size' => 'Party size must be between 1 and 50.']);
        }
        if ($reservedFor->isPast()) {
            throw ValidationException::withMessages(['reserved_for' => 'Please choose a future time.']);
        }
        if ($customer !== null && $customer->tenant_id !== $branch->tenant_id) {
            throw ValidationException::withMessages(['customer_id' => 'Customer belongs to another restaurant.']);
        }

        return DB::transaction(function () use ($branch, $name, $phone, $partySize, $reservedFor, $customer, $notes) {
            $table = $this->assignTable($branch, $partySize, $reservedFor);
            if ($table === null) {
                throw ValidationException::withMessages(['reserved_for' => 'No table is available for that time. Please join the waitlist or choose another time.']);
            }

            return Reservation::create([
                'tenant_id' => $branch->tenant_id,
                'branch_id' => $branch->id,
                'customer_id' => $customer?->id,
                'name' => $name,
                'phone' => $phone,
                'party_size' => $partySize,
                'reserved_for' => $reservedFor,
                'status' => 'confirmed',
                'table_id' => $table->id,
                'notes' => $notes,
                'manage_token' => (string) Str::uuid(),
            ]);
        });
    }

    /**
     * Smallest table that fits the party and is free in the
     * window. Candidate table rows are locked inside the booking
     * transaction so concurrent bookings serialize on them: two
     * simultaneous requests for the last free table cannot both
     * confirm. Tables occupied by a live session are excluded
     * for near-term bookings the session would still overlap.
     */
    public function assignTable(Branch $branch, int $partySize, CarbonInterface $reservedFor): ?DiningTable
    {
        $windowStart = $reservedFor->copy()->subMinutes(self::WINDOW_MINUTES);
        $windowEnd = $reservedFor->copy()->addMinutes(self::WINDOW_MINUTES);

        $candidates = DiningTable::query()
            ->where('branch_id', $branch->id)
            ->where('seats', '>=', $partySize)
            ->orderBy('seats')
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        if ($candidates->isEmpty()) {
            return null;
        }

        $busyTableIds = Reservation::query()
            ->where('branch_id', $branch->id)
            ->where('status', 'confirmed')
            ->whereBetween('reserved_for', [$windowStart, $windowEnd])
            ->lockForUpdate()
            ->pluck('table_id')
            ->filter()
            ->all();

        // A table with a live session cannot host a booking that
        // starts before the session could plausibly end.
        if ($reservedFor->lessThan(now()->addMinutes(self::WINDOW_MINUTES))) {
            $occupied = TableSession::query()
                ->whereIn('table_id', $candidates->pluck('id'))
                ->whereIn('status', TableSession::ACTIVE_STATUSES)
                ->pluck('table_id')
                ->all();
            $busyTableIds = array_merge($busyTableIds, $occupied);
        }

        return $candidates->first(fn (DiningTable $t) => ! in_array($t->id, $busyTableIds, true));
    }

    public function cancel(Reservation $reservation): Reservation
    {
        return DB::transaction(function () use ($reservation) {
            $locked = Reservation::query()->lockForUpdate()->findOrFail($reservation->id);
            if ($locked->status !== 'confirmed') {
                throw ValidationException::withMessages(['status' => 'Only a confirmed reservation can be cancelled.']);
            }
            $locked->forceFill(['status' => 'cancelled', 'version' => $locked->version + 1])->save();

            return $locked;
        });
    }

    public function markNoShow(Reservation $reservation): Reservation
    {
        return DB::transaction(function () use ($reservation) {
            $locked = Reservation::query()->lockForUpdate()->findOrFail($reservation->id);
            if ($locked->status !== 'confirmed') {
                throw ValidationException::withMessages(['status' => 'Only a confirmed reservation can be marked no-show.']);
            }
            $locked->forceFill(['status' => 'no_show', 'version' => $locked->version + 1])->save();

            return $locked;
        });
    }

    /** Seat a confirmed reservation: opens its table session (source=reservation). */
    public function seat(Reservation $reservation, ?TenantMembership $actor, ?DiningTable $table = null): TableSession
    {
        return DB::transaction(function () use ($reservation, $actor, $table) {
            $reservation = Reservation::query()->lockForUpdate()->findOrFail($reservation->id);
            if ($reservation->status !== 'confirmed') {
                throw ValidationException::withMessages(['status' => 'Only a confirmed reservation can be seated.']);
            }
            $table ??= $reservation->table()->firstOrFail();
            if ($table->branch_id !== $reservation->branch_id) {
                throw ValidationException::withMessages(['table_id' => 'Table belongs to another branch.']);
            }

            $session = $this->sessions->open($table, $reservation->party_size, $actor, 'reservation');
            $session->forceFill(['reservation_id' => $reservation->id])->save();
            $reservation->forceFill([
                'status' => 'seated',
                'table_id' => $table->id,
                'version' => $reservation->version + 1,
            ])->save();

            return $session;
        });
    }

    public function joinWaitlist(Branch $branch, string $name, string $phone, int $partySize, ?int $quotedWaitMinutes = null): WaitlistEntry
    {
        if ($partySize < 1 || $partySize > 50) {
            throw ValidationException::withMessages(['party_size' => 'Party size must be between 1 and 50.']);
        }

        return WaitlistEntry::create([
            'tenant_id' => $branch->tenant_id,
            'branch_id' => $branch->id,
            'name' => $name,
            'phone' => $phone,
            'party_size' => $partySize,
            'status' => 'waiting',
            'quoted_wait_minutes' => $quotedWaitMinutes,
        ]);
    }

    public function notify(WaitlistEntry $entry): WaitlistEntry
    {
        return DB::transaction(function () use ($entry) {
            $locked = WaitlistEntry::query()->lockForUpdate()->findOrFail($entry->id);
            if ($locked->status !== 'waiting') {
                throw ValidationException::withMessages(['status' => 'Only a waiting entry can be notified.']);
            }
            $locked->forceFill(['status' => 'notified', 'notified_at' => now()])->save();

            return $locked;
        });
    }

    public function seatFromWaitlist(WaitlistEntry $entry, DiningTable $table, ?TenantMembership $actor): TableSession
    {
        if ($table->branch_id !== $entry->branch_id) {
            throw ValidationException::withMessages(['table_id' => 'Table belongs to another branch.']);
        }

        return DB::transaction(function () use ($entry, $table, $actor) {
            $locked = WaitlistEntry::query()->lockForUpdate()->findOrFail($entry->id);
            if (! in_array($locked->status, ['waiting', 'notified'], true)) {
                throw ValidationException::withMessages(['status' => 'This waitlist entry cannot be seated.']);
            }
            $session = $this->sessions->open($table, $locked->party_size, $actor, 'waitlist');
            $locked->forceFill(['status' => 'seated', 'seated_table_session_id' => $session->id])->save();

            return $session;
        });
    }

    public function expire(WaitlistEntry $entry): WaitlistEntry
    {
        return DB::transaction(function () use ($entry) {
            $locked = WaitlistEntry::query()->lockForUpdate()->findOrFail($entry->id);
            if (! in_array($locked->status, ['waiting', 'notified'], true)) {
                throw ValidationException::withMessages(['status' => 'This waitlist entry cannot be expired.']);
            }
            $locked->forceFill(['status' => 'expired'])->save();

            return $locked;
        });
    }
}
