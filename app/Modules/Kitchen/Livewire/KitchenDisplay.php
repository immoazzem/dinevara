<?php

namespace App\Modules\Kitchen\Livewire;

use App\Modules\Identity\RolePermissions;
use App\Modules\Kitchen\Actions\KitchenActions;
use App\Modules\Kitchen\Models\KitchenTicket;
use App\Modules\Kitchen\Models\KitchenTicketItem;
use App\Modules\Menu\Models\BranchProduct;
use App\Modules\Menu\Models\Product;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Tenancy\TenantSettings;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Full kitchen display (P2B-02): station boards, expo view, timers
 * with amber/red escalation, new-ticket sound, priority bump and the
 * 86 quick action. Polls as a fallback; realtime (P2B-03) layers on
 * top and flips the connection badge.
 */
#[Layout('layouts.staff-wide')]
class KitchenDisplay extends Component
{
    public string $board = 'all'; // all | kitchen | grill | bar | expo

    public bool $soundOn = true;

    public int $lastTicketId = 0;

    public string $notice = '';

    public string $error = '';

    public function mount(): void
    {
        $this->authorizeOperate();
        $this->lastTicketId = (int) KitchenTicket::query()->max('id');
    }

    /**
     * Server-side authorization for every KDS action: an active
     * membership with kitchen.operate, and the ticket must belong
     * to the membership's branch scope. Client-supplied ids are
     * never trusted beyond a scoped lookup.
     */
    private function authorizeOperate(?int $ticketBranchId = null): void
    {
        $context = app(TenantContext::class);
        $membership = $context->membership();
        abort_unless($membership && RolePermissions::allows($membership, 'kitchen.operate'), 403);

        if ($ticketBranchId !== null) {
            $branch = $context->branch();
            abort_unless($branch === null || $branch->id === $ticketBranchId, 403);
            abort_unless($membership->branch_id === null || (int) $membership->branch_id === $ticketBranchId, 403);
        }
    }

    public function setBoard(string $board): void
    {
        $this->board = in_array($board, ['all', 'kitchen', 'grill', 'bar', 'expo'], true) ? $board : 'all';
    }

    public function toggleSound(): void
    {
        $this->soundOn = ! $this->soundOn;
    }

    public function advance(int $ticketItemId): void
    {
        $item = KitchenTicketItem::query()->with('ticket')->findOrFail($ticketItemId);
        $this->authorizeOperate($item->ticket->branch_id);
        $actions = app(KitchenActions::class);

        $this->error = '';
        try {
            match ($item->status) {
                'queued' => $actions->startItem($item),
                'preparing' => $actions->readyItem($item),
                'ready' => $actions->serveItem($item),
                default => null,
            };
        } catch (ValidationException $e) {
            // Domain blocks (strict stock, voided, cancelled)
            // must be explained on the board, not vanish into a
            // Livewire error dialog. The serve transaction has
            // already rolled back: nothing was deducted.
            $reason = collect($e->errors())->flatten()->first() ?? 'This item could not be updated.';
            $this->error = $item->status === 'ready'
                ? "This item was not served. {$reason}"
                : "This item could not be updated. {$reason}";
        }
    }

    public function serveTicket(int $ticketId): void
    {
        $ticket = KitchenTicket::query()->findOrFail($ticketId);
        $this->authorizeOperate($ticket->branch_id);
        $this->error = '';
        $readyBefore = $ticket->items()->where('status', 'ready')->count();
        try {
            app(KitchenActions::class)->serveTicket($ticket);
        } catch (ValidationException $e) {
            // Serve-all is per-item atomic: items before the
            // blocked one stay served. Say exactly that instead
            // of implying the whole ticket failed or succeeded.
            $stillReady = $ticket->items()->where('status', 'ready')->count();
            $served = max(0, $readyBefore - $stillReady);
            $reason = collect($e->errors())->flatten()->first() ?? 'An item could not be served.';
            $this->error = $served > 0
                ? "Serve all partially completed: {$served} served, {$stillReady} still ready. {$reason}"
                : "Serve all blocked: 0 served, {$stillReady} still ready. {$reason}";
        }
    }

    public function bump(int $ticketId): void
    {
        $ticket = KitchenTicket::query()->findOrFail($ticketId);
        $this->authorizeOperate($ticket->branch_id);
        app(KitchenActions::class)->bumpPriority($ticket);
    }

    public function eightySix(int $productId): void
    {
        $context = app(TenantContext::class);
        $membership = $context->membership();
        abort_unless($membership && RolePermissions::allows($membership, 'menu.86'), 403);

        $branch = $context->branch();
        abort_unless($branch !== null, 422);

        $product = Product::query()->findOrFail($productId);
        app(KitchenActions::class)->eightySix($product, $branch);
        $this->notice = "{$product->name_en} is 86'd at {$branch->name} — hidden from POS, QR and the public menu.";
    }

    public function restore(int $productId): void
    {
        $context = app(TenantContext::class);
        $membership = $context->membership();
        abort_unless($membership && RolePermissions::allows($membership, 'menu.86'), 403);

        $branch = $context->branch();
        abort_unless($branch !== null, 422);

        $product = Product::query()->findOrFail($productId);
        app(KitchenActions::class)->restore($product, $branch);
        $this->notice = "{$product->name_en} is back on the menu at {$branch->name}.";
    }

    /** Called by the poll cycle: returns true when a newer ticket arrived (drives the beep). */
    public function checkNewTickets(): bool
    {
        $max = (int) KitchenTicket::query()->max('id');
        $isNew = $max > $this->lastTicketId;
        $this->lastTicketId = max($this->lastTicketId, $max);

        return $isNew;
    }

    public function render()
    {
        $context = app(TenantContext::class);
        $branch = $context->branch();
        $branchId = $branch?->id;

        $tickets = KitchenTicket::query()
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->whereIn('status', ['new', 'preparing', 'ready'])
            ->with(['items.orderItem.modifiers', 'items.orderItem.product', 'order', 'tableSession.table'])
            ->orderByDesc('priority')
            ->orderBy('fired_at')
            ->get();

        $settings = app(TenantSettings::class);
        $amber = (int) $settings->get('kds_amber_minutes', 8);
        $red = (int) $settings->get('kds_red_minutes', 15);

        $expo = $tickets
            ->groupBy(fn (KitchenTicket $t) => $t->table_session_id ?? 'order-'.$t->order_id)
            ->map(function ($group) {
                $items = $group->flatMap->items;
                $ready = $items->where('status', 'ready')->count();
                $served = $items->where('status', 'served')->count();

                return [
                    'tickets' => $group,
                    'table' => $group->first()->tableSession?->table->name ?? 'Takeaway',
                    'total' => $items->count(),
                    'ready' => $ready,
                    'served' => $served,
                    'allReady' => $items->isNotEmpty() && $items->every(fn ($i) => in_array($i->status, ['ready', 'served'], true)),
                ];
            });

        $eightySixed = $branch
            ? BranchProduct::query()->where('branch_id', $branch->id)->where('is_available', false)->with('product')->get()
            : collect();

        return view('livewire.kitchen.display', [
            'realtimeChannel' => $branch ? "tenant.{$context->get()->id}.branch.{$branch->id}" : '',
            'ticketsByStation' => $tickets->groupBy('station'),
            'expo' => $expo,
            'amberMinutes' => $amber,
            'redMinutes' => $red,
            'eightySixed' => $eightySixed,
            'openCount' => $tickets->count(),
        ]);
    }
}
