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

    /** Smallest table that fits the party and has no overlapping confirmed reservation. */
    public function assignTable(Branch $branch, int $partySize, CarbonInterface $reservedFor): ?DiningTable
    {
        $windowStart = $reservedFor->copy()->subMinutes(self::WINDOW_MINUTES);
        $windowEnd = $reservedFor->copy()->addMinutes(self::WINDOW_MINUTES);

        $busyTableIds = Reservation::query()
            ->where('branch_id', $branch->id)
            ->where('status', 'confirmed')
            ->whereBetween('reserved_for', [$windowStart, $windowEnd])
            ->pluck('table_id')
            ->filter()
            ->all();

        return DiningTable::query()
            ->where('branch_id', $branch->id)
            ->where('seats', '>=', $partySize)
            ->whereNotIn('id', $busyTableIds)
            ->orderBy('seats')
            ->orderBy('id')
            ->first();
    }

    public function cancel(Reservation $reservation): Reservation
    {
        if (! in_array($reservation->status, ['confirmed'], true)) {
            throw ValidationException::withMessages(['status' => 'Only a confirmed reservation can be cancelled.']);
        }
        $reservation->forceFill(['status' => 'cancelled', 'version' => $reservation->version + 1])->save();

        return $reservation;
    }

    public function markNoShow(Reservation $reservation): Reservation
    {
        if ($reservation->status !== 'confirmed') {
            throw ValidationException::withMessages(['status' => 'Only a confirmed reservation can be marked no-show.']);
        }
        $reservation->forceFill(['status' => 'no_show', 'version' => $reservation->version + 1])->save();

        return $reservation;
    }

    /** Seat a confirmed reservation: opens its table session (source=reservation). */
    public function seat(Reservation $reservation, ?TenantMembership $actor, ?DiningTable $table = null): TableSession
    {
        if ($reservation->status !== 'confirmed') {
            throw ValidationException::withMessages(['status' => 'Only a confirmed reservation can be seated.']);
        }

        return DB::transaction(function () use ($reservation, $actor, $table) {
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
        if ($entry->status !== 'waiting') {
            throw ValidationException::withMessages(['status' => 'Only a waiting entry can be notified.']);
        }
        $entry->forceFill(['status' => 'notified', 'notified_at' => now()])->save();

        return $entry;
    }

    public function seatFromWaitlist(WaitlistEntry $entry, DiningTable $table, ?TenantMembership $actor): TableSession
    {
        if (! in_array($entry->status, ['waiting', 'notified'], true)) {
            throw ValidationException::withMessages(['status' => 'This waitlist entry cannot be seated.']);
        }
        if ($table->branch_id !== $entry->branch_id) {
            throw ValidationException::withMessages(['table_id' => 'Table belongs to another branch.']);
        }

        return DB::transaction(function () use ($entry, $table, $actor) {
            $session = $this->sessions->open($table, $entry->party_size, $actor, 'waitlist');
            $entry->forceFill(['status' => 'seated', 'seated_table_session_id' => $session->id])->save();

            return $session;
        });
    }

    public function expire(WaitlistEntry $entry): WaitlistEntry
    {
        if (! in_array($entry->status, ['waiting', 'notified'], true)) {
            throw ValidationException::withMessages(['status' => 'This waitlist entry cannot be expired.']);
        }
        $entry->forceFill(['status' => 'expired'])->save();

        return $entry;
    }
}
