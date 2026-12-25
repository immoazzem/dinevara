<?php

namespace App\Modules\Pos\Livewire;

use App\Modules\Billing\Actions\BillingActions;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Billing\Models\InvoiceLine;
use App\Modules\Customers\Models\Customer;
use App\Modules\Floor\Actions\TableSessionActions;
use App\Modules\Floor\Models\Branch;
use App\Modules\Floor\Models\DiningTable;
use App\Modules\Floor\Models\TableSession;
use App\Modules\Identity\Models\TenantMembership;
use App\Modules\Identity\RolePermissions;
use App\Modules\Menu\Models\Modifier;
use App\Modules\Menu\Models\Product;
use App\Modules\Menu\Services\MenuService;
use App\Modules\Ordering\Actions\PlaceOrder;
use App\Modules\Ordering\Models\Order;
use App\Modules\Ordering\Models\OrderItem;
use App\Modules\Tenancy\TenantContext;
use App\Support\BdPhone;
use App\Support\Money;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Touch-friendly POS (P1-07, corrective pass): dine-in and takeaway
 * ordering with a modifier picker, billing with discounts and splits,
 * stable payment idempotency keys, invoice reopening and receipt
 * reprinting. All pricing and money math is server-side; monetary
 * input is parsed from decimal strings into integer minor units.
 */
#[Layout('layouts.staff-wide')]
class PosScreen extends Component
{
    public string $mode = 'dine_in';

    public ?int $tableId = null;

    public ?int $sessionId = null;

    /** @var array<int, array{product_id: int, qty: int, modifiers: array<int>}> */
    public array $cart = [];

    public string $idempotencyKey = '';

    public ?int $lastOrderId = null;

    public ?int $invoiceId = null;

    // Modifier picker state.
    public ?int $pickerProductId = null;

    public ?int $pickerLineIndex = null;

    /** @var array<int, array<int>> group id => selected modifier ids */
    public array $pickerSelection = [];

    public string $pickerError = '';

    // Billing inputs (decimal strings, parsed to integers server-side).
    public string $discountPercent = '';

    public string $loyaltyPoints = '';

    /** Optional customer mobile for loyalty earn/redeem at the counter. */
    public string $customerPhone = '';

    public int $splitCount = 2;

    /** @var array<int, int> order item id => guest number (1 or 2) */
    public array $itemGuests = [];

    // Payment state. The key is stable across retries of one attempt.
    public string $payMethod = 'cash';

    public string $tendered = '';

    public string $paymentKey = '';

    public string $overrideReason = '';

    public string $message = '';

    public bool $showCash = false;

    public function mount(): void
    {
        $this->idempotencyKey = (string) Str::uuid();
        $this->paymentKey = (string) Str::uuid();
        $this->resolveBranch();
    }

    public function hydrate(): void
    {
        // Livewire update requests do not re-run mount(); without this
        // the branch context is lost and the menu renders empty after
        // the first interaction.
        $this->resolveBranch();
    }

    private function resolveBranch(): void
    {
        $context = app(TenantContext::class);
        if (! $context->branch()) {
            $membership = $context->membership();
            $branch = $membership?->branch()->first()
                ?? $context->get()?->branches()->orderBy('id')->first();
            if ($branch) {
                $context->setBranch($branch);
            }
        }
    }

    /**
     * Customer-specific loyalty state belongs to one transaction
     * only. Changing table, mode, reopening an invoice or
     * finishing a bill clears it so the next customer can never
     * inherit the previous customer's phone or points.
     */
    private function clearCustomerState(): void
    {
        $this->customerPhone = '';
        $this->loyaltyPoints = '';
        // Discount input belongs to one transaction too: a
        // percentage typed for one table must never reprice the
        // next. Blank resets on every switch; a deliberate "0"
        // is preserved within its transaction until then
        // (QA round 4).
        $this->discountPercent = '';
    }

    private function membership(): ?TenantMembership
    {
        return app(TenantContext::class)->membership();
    }

    private function canCharge(): bool
    {
        return RolePermissions::allows($this->membership(), 'billing.charge');
    }

    private function canViewBilling(): bool
    {
        return RolePermissions::allows($this->membership(), 'billing.view');
    }

    /**
     * Financial actions (issuing invoices, splits, collecting
     * payment) require billing.charge server-side — the POS is
     * reachable by waiters through order.place, but waiters must
     * never move money. Denial is a hard 403 before any state
     * changes, so denied attempts leave records untouched.
     */
    private function guardBillingCharge(): void
    {
        abort_unless($this->canCharge(), 403, 'You do not have permission to collect payment.');
    }

    /**
     * Branch ownership for POS records. A branch-assigned
     * membership may only touch its own branch's tables,
     * sessions and invoices. An unassigned membership (owner,
     * tenant-wide manager) may work any branch; selecting a
     * record from another branch switches this POS's operating
     * branch to it, so payments, cash sessions and business
     * dates always attribute to the record's branch.
     */
    private function guardBranch(int $branchId): void
    {
        $membership = $this->membership();
        abort_unless($membership !== null, 403, 'No active staff membership.');

        if ($membership->branch_id !== null) {
            abort_unless((int) $membership->branch_id === $branchId, 403, 'That record belongs to another branch.');

            return;
        }

        $context = app(TenantContext::class);
        $currentBranch = $context->branch();
        if ($currentBranch === null || (int) $currentBranch->id !== $branchId) {
            $branch = Branch::query()->findOrFail($branchId);
            $context->setBranch($branch);
        }
    }

    private function branchPermitted(int $branchId): bool
    {
        $membership = $this->membership();

        return $membership !== null
            && ($membership->branch_id === null || (int) $membership->branch_id === $branchId);
    }

    public function setMode(string $mode): void
    {
        $this->mode = $mode === 'takeaway' ? 'takeaway' : 'dine_in';
        $this->cart = [];
        $this->invoiceId = null;
        $this->lastOrderId = null;
        $this->clearCustomerState();
        if ($this->mode === 'takeaway') {
            $this->tableId = null;
            $this->sessionId = null;
        }
        $this->message = '';
    }

    public function selectTable(int $tableId): void
    {
        $table = DiningTable::query()->findOrFail($tableId);
        $this->guardBranch((int) $table->branch_id);
        $this->tableId = $table->id;
        $session = $table->activeSession();
        if (! $session) {
            $session = app(TableSessionActions::class)->open($table, 2, app(TenantContext::class)->membership());
        }
        $this->sessionId = $session->id;
        $this->cart = [];
        $this->invoiceId = null;
        $this->lastOrderId = null;
        $this->clearCustomerState();
        $this->idempotencyKey = (string) Str::uuid();
        $this->message = '';
    }

    // ---- Modifier picker ----

    public function addProduct(int $productId): void
    {
        $product = Product::query()->with('modifierGroups.modifiers', 'category.modifierGroups.modifiers')->findOrFail($productId);
        $groups = $this->groupsFor($product);

        if ($groups->isEmpty()) {
            $this->pushLine($productId, []);

            return;
        }

        $this->pickerProductId = $productId;
        $this->pickerLineIndex = null;
        $this->pickerSelection = [];
        $this->pickerError = '';
    }

    public function editLine(int $index): void
    {
        $line = $this->cart[$index] ?? null;
        if (! $line) {
            return;
        }
        $this->pickerProductId = $line['product_id'];
        $this->pickerLineIndex = $index;
        $this->pickerSelection = $this->selectionByGroup($line['modifiers']);
        $this->pickerError = '';
    }

    public function toggleModifier(int $groupId, int $modifierId): void
    {
        $selected = $this->pickerSelection[$groupId] ?? [];
        if (in_array($modifierId, $selected, true)) {
            $selected = array_values(array_diff($selected, [$modifierId]));
        } else {
            $selected[] = $modifierId;
        }
        $this->pickerSelection[$groupId] = $selected;
        $this->pickerError = '';
    }

    public function confirmPicker(): void
    {
        $branch = app(TenantContext::class)->branch();
        $modifierIds = collect($this->pickerSelection)->flatten()->map(fn ($id) => (int) $id)->all();

        try {
            app(MenuService::class)->priceLine($branch, $this->pickerProductId, 1, $modifierIds);
        } catch (ValidationException $e) {
            $this->pickerError = collect($e->errors())->flatten()->first() ?? 'Invalid modifier selection.';

            return;
        }

        if ($this->pickerLineIndex !== null) {
            $this->cart[$this->pickerLineIndex]['modifiers'] = $modifierIds;
        } else {
            $this->pushLine($this->pickerProductId, $modifierIds);
        }

        $this->pickerProductId = null;
        $this->pickerLineIndex = null;
        $this->pickerSelection = [];
    }

    public function cancelPicker(): void
    {
        $this->pickerProductId = null;
        $this->pickerLineIndex = null;
        $this->pickerSelection = [];
        $this->pickerError = '';
    }

    public function changeQty(int $index, int $delta): void
    {
        $this->cart[$index]['qty'] += $delta;
        if ($this->cart[$index]['qty'] < 1) {
            unset($this->cart[$index]);
            $this->cart = array_values($this->cart);
        }
    }

    public function removeLine(int $index): void
    {
        unset($this->cart[$index]);
        $this->cart = array_values($this->cart);
    }

    // ---- Ordering ----

    /** Resolve the optional loyalty customer by mobile number. */
    private function loyaltyCustomer(): ?Customer
    {
        $phone = BdPhone::normalize($this->customerPhone);
        if ($phone === null) {
            return null;
        }

        return Customer::query()->where('phone', $phone)->first();
    }

    public function placeOrder(): void
    {
        $branch = app(TenantContext::class)->branch();
        $session = $this->mode === 'dine_in' && $this->sessionId
            ? TableSession::query()->find($this->sessionId)
            : null;

        // Attach the counter customer (when staff entered their
        // mobile) so loyalty earn/redeem works for counter sales.
        $customer = $this->loyaltyCustomer();
        if (trim($this->customerPhone) !== '' && $customer === null) {
            $this->message = 'No customer account found for that mobile number; order placed without loyalty.';
        }

        $order = app(PlaceOrder::class)->execute(
            $branch,
            array_values($this->cart),
            $this->idempotencyKey,
            $session,
            app(TenantContext::class)->membership(),
            'pos',
            $this->mode === 'takeaway' ? 'takeaway' : 'dine_in',
            $customer?->name,
            $customer?->phone,
            true,
            $customer,
        );

        $this->lastOrderId = $order->id;
        $this->cart = [];
        $this->idempotencyKey = (string) Str::uuid();
        $this->message = 'Order #'.$order->id.' fired to kitchen.';
    }

    // ---- Billing ----

    /**
     * Move the session to bill_requested unless the guest (QR) or
     * staff already did — billing a bill-requested session must
     * not fail on the duplicate transition.
     */
    private function ensureBillRequested(TableSession $session): void
    {
        if ($session->status === 'open') {
            app(TableSessionActions::class)->requestBill($session, app(TenantContext::class)->membership());
        }
    }

    public function bill(): void
    {
        $this->guardBillingCharge();
        if ($this->mode !== 'takeaway') {
            $session = TableSession::query()->findOrFail($this->sessionId);
            $this->guardBranch((int) $session->branch_id);
        } else {
            $order = Order::query()->findOrFail($this->lastOrderId);
            $this->guardBranch((int) $order->branch_id);
        }
        $discountBp = $this->discountBp();
        $loyaltyPoints = max(0, (int) $this->loyaltyPoints);
        try {
            if ($this->mode === 'takeaway') {
                $order = Order::query()->findOrFail($this->lastOrderId);
                $invoices = app(BillingActions::class)->issueForOrderInvoices($order, $discountBp, null, null, $loyaltyPoints);
            } else {
                $session = TableSession::query()->findOrFail($this->sessionId);
                $this->ensureBillRequested($session);
                $invoices = app(BillingActions::class)->issueForSessionInvoices($session->fresh(), $discountBp, null, null, $loyaltyPoints, $this->loyaltyCustomer());
            }
        } catch (ValidationException $e) {
            $this->message = collect($e->errors())->flatten()->first() ?? 'Billing failed.';

            return;
        }
        // The invoice now pins its loyalty customer; the entered
        // phone/points must not leak into the next bill.
        $this->clearCustomerState();
        $this->selectInvoice($invoices[0]->id);
        if (count($invoices) === 1) {
            $this->message = 'Invoice #'.$invoices[0]->invoice_no.' issued: '.$this->money($invoices[0]->total_minor);
        } else {
            // P2 policy A: historical reissue + new-items invoice.
            // Name every invoice and the combined total so the
            // cashier collects both; the table invoice list below
            // shows each outstanding balance.
            $parts = array_map(fn (Invoice $i) => '#'.$i->invoice_no.' '.$this->money($i->total_minor), $invoices);
            $total = array_sum(array_map(fn (Invoice $i) => $i->total_minor, $invoices));
            $this->message = count($invoices).' invoices issued: '.implode(' + ', $parts).' = '.$this->money($total).'. Pay each below.';
        }
    }

    public function splitEvenly(): void
    {
        $this->guardBillingCharge();
        if (max(0, (int) $this->loyaltyPoints) > 0) {
            $this->message = 'Loyalty redemption applies to a single bill. Clear the points or issue one invoice instead of splitting.';

            return;
        }
        $session = TableSession::query()->findOrFail($this->sessionId);
        $this->guardBranch((int) $session->branch_id);
        $this->ensureBillRequested($session);
        try {
            $invoices = app(BillingActions::class)->splitEvenly($session->fresh(), max(2, $this->splitCount), $this->discountBp());
        } catch (ValidationException $e) {
            $this->message = collect($e->errors())->flatten()->first() ?? 'Split failed.';

            return;
        }
        $this->selectInvoice($invoices[0]->id);
        $this->message = 'Split into '.count($invoices).' invoices. Pay each below.';
    }

    /**
     * Session items with billable residual, including partially
     * covered items (QA round 4): each clone carries
     * residual_minor so item selection exposes exactly what is
     * left to bill, never the original line total.
     */
    private function billableItems(TableSession $session)
    {
        $items = OrderItem::query()
            ->whereHas('order', fn ($q) => $q->where('table_session_id', $session->id)->where('order_status', '!=', 'cancelled'))
            ->whereNull('voided_at')
            ->orderBy('id')
            ->get();
        $covered = InvoiceLine::query()
            ->whereIn('order_item_id', $items->pluck('id'))
            ->whereHas('invoice', fn ($q) => $q->where('status', '!=', 'voided'))
            ->groupBy('order_item_id')
            ->selectRaw('order_item_id, SUM(line_total_minor) as covered_minor')
            ->pluck('covered_minor', 'order_item_id');

        return $items->map(function (OrderItem $item) use ($covered) {
            $clone = clone $item;
            $clone->residual_minor = max(0, (int) $item->line_total_minor - (int) ($covered[$item->id] ?? 0));
            $clone->covered_minor = (int) ($covered[$item->id] ?? 0);

            return $clone;
        })->filter(fn (OrderItem $item) => $item->residual_minor > 0
            || ((int) $item->line_total_minor === 0 && $item->covered_minor === 0 && ! $item->invoiceLines()->whereHas('invoice', fn ($q) => $q->where('status', '!=', 'voided'))->exists()))
            ->values();
    }

    public function splitByItems(): void
    {
        $this->guardBillingCharge();
        if (max(0, (int) $this->loyaltyPoints) > 0) {
            $this->message = 'Loyalty redemption applies to a single bill. Clear the points or issue one invoice instead of splitting.';

            return;
        }
        $session = TableSession::query()->findOrFail($this->sessionId);
        $this->guardBranch((int) $session->branch_id);
        $billable = $this->billableItems($session);
        if ($billable->contains(fn ($item) => $item->covered_minor > 0 && $item->residual_minor < (int) $item->line_total_minor)) {
            $this->message = 'Some items are partially covered by an earlier invoice (residual shown per item). Issue the normal bill for the residual instead of splitting by items.';

            return;
        }
        $groups = [1 => [], 2 => []];
        foreach ($billable as $item) {
            $groups[(int) ($this->itemGuests[$item->id] ?? 1)][] = $item->id;
        }
        if ($groups[1] === [] || $groups[2] === []) {
            $this->message = 'Assign items to both guests before splitting.';

            return;
        }
        $this->ensureBillRequested($session);
        try {
            $invoices = app(BillingActions::class)->splitByItems($session->fresh(), array_values($groups), $this->discountBp());
        } catch (ValidationException $e) {
            $this->message = collect($e->errors())->flatten()->first() ?? 'Split failed.';

            return;
        }
        $this->selectInvoice($invoices[0]->id);
        $this->message = 'Split by items into '.count($invoices).' invoices.';
    }

    public function selectInvoice(int $invoiceId): void
    {
        abort_unless($this->canViewBilling(), 403, 'You do not have permission to view invoices.');
        $invoice = Invoice::query()->findOrFail($invoiceId);
        $this->guardBranch((int) $invoice->branch_id);

        // Reopening an invoice switches transactions: the
        // previous customer's phone/points must not carry over.
        $this->clearCustomerState();
        $this->invoiceId = $invoiceId;
        // A new logical payment attempt gets a fresh key; retries of the
        // same attempt (double-tap, network retry) reuse it.
        $this->paymentKey = (string) Str::uuid();
        $this->tendered = '';

        // The transaction context is derived from the invoice
        // itself, never inherited from whatever was on screen:
        // a dine-in invoice restores its table/session; a
        // takeaway invoice clears any stale table/session so
        // payment can never close or modify an unrelated table.
        if ($invoice->table_session_id) {
            $this->sessionId = $invoice->table_session_id;
            $this->tableId = $invoice->tableSession?->table_id;
            $this->mode = 'dine_in';
            $this->lastOrderId = $invoice->order_id;
        } else {
            $this->sessionId = null;
            $this->tableId = null;
            $this->mode = 'takeaway';
            $this->lastOrderId = $invoice->order_id;
        }
        $this->cart = [];
    }

    // ---- Payment & close (spec 8.2) ----

    public function pay(): void
    {
        $this->guardBillingCharge();
        $invoice = Invoice::query()->findOrFail($this->invoiceId);
        $this->guardBranch((int) $invoice->branch_id);
        $branch = app(TenantContext::class)->branch();
        $tendered = null;
        if ($this->payMethod === 'cash' && $this->tendered !== '') {
            try {
                $tendered = Money::parseDecimal($this->tendered)->minor;
            } catch (\InvalidArgumentException) {
                $this->message = 'Enter the tendered amount as a number, e.g. 500 or 500.50.';

                return;
            }
        }

        $payment = app(BillingActions::class)->recordPayment(
            $branch,
            $this->payMethod,
            $invoice->balance_minor_cache,
            [$invoice->id => $invoice->balance_minor_cache],
            $this->paymentKey,
            app(TenantContext::class)->membership(),
            $tendered,
        );

        // Attempt settled: the next payment is a new logical attempt.
        $this->paymentKey = (string) Str::uuid();
        $this->tendered = '';

        $change = $payment->change_minor > 0 ? ' Change: '.$this->money($payment->change_minor).'.' : '';

        // Payment follows the invoice's own context: a takeaway
        // invoice (no table session) never touches a table, and
        // a dine-in invoice acts on its own session only.
        if ($invoice->table_session_id === null) {
            // Policy A takeaway: sibling invoices for the same
            // order may still be outstanding — never clear the
            // checkout context while they remain unpaid, even
            // when the branch-wide list is crowded (QA round 4).
            $sibling = $invoice->order_id ? Invoice::query()
                ->where('order_id', $invoice->order_id)
                ->where('status', '!=', 'voided')
                ->where('balance_minor_cache', '>', 0)
                ->orderBy('id')->first() : null;
            if ($sibling) {
                $this->message = 'Payment recorded.'.$change.' Another invoice for this order is still open: #'.$sibling->invoice_no.' '.$this->money($sibling->balance_minor_cache).' due.';
                $this->selectInvoice($sibling->id);

                return;
            }
            $this->message = 'Paid.'.$change;
            $this->invoiceId = null;
            $this->sessionId = null;
            $this->tableId = null;
            $this->clearCustomerState();

            return;
        }

        $session = TableSession::query()->findOrFail($invoice->table_session_id);
        if (! $session->hasCompleteFinancialCoverage()) {
            $this->message = 'Payment recorded.'.$change.' Other items on this table are not invoiced yet — table stays open.';

            return;
        }
        if ($session->hasUnpaidInvoices()) {
            $this->message = 'Payment recorded.'.$change.' Other invoices on this table are still open.';

            return;
        }
        if (! $session->fulfilmentTerminal()) {
            // Spec 8.2: payment before serving is fine, but the table
            // stays open until the kitchen finishes.
            $this->message = 'Paid.'.$change.' Kitchen is still working — table stays open until everything is served.';

            return;
        }

        app(TableSessionActions::class)->close($session, app(TenantContext::class)->membership());
        $this->message = 'Paid.'.$change.' Table closed.';
        $this->sessionId = null;
        $this->tableId = null;
        $this->invoiceId = null;
        $this->clearCustomerState();
    }

    public function closeTable(): void
    {
        $session = TableSession::query()->findOrFail($this->sessionId);
        $this->guardBranch((int) $session->branch_id);
        try {
            app(TableSessionActions::class)->close($session, app(TenantContext::class)->membership());
            $this->message = 'Table closed.';
            $this->sessionId = null;
            $this->tableId = null;
            $this->invoiceId = null;
            $this->clearCustomerState();
        } catch (ValidationException $e) {
            $this->message = collect($e->errors())->flatten()->first() ?? 'Table cannot be closed yet.';
        }
    }

    public function overrideClose(): void
    {
        $session = TableSession::query()->findOrFail($this->sessionId);
        $this->guardBranch((int) $session->branch_id);
        try {
            app(TableSessionActions::class)->close(
                $session,
                app(TenantContext::class)->membership(),
                managerOverride: true,
                overrideReason: $this->overrideReason,
            );
            $this->message = 'Table closed by manager override.';
            $this->sessionId = null;
            $this->tableId = null;
            $this->invoiceId = null;
            $this->clearCustomerState();
        } catch (ValidationException $e) {
            $this->message = collect($e->errors())->flatten()->first() ?? 'Override not allowed.';
        }
    }

    // ---- Helpers ----

    private function pushLine(int $productId, array $modifierIds): void
    {
        sort($modifierIds);
        foreach ($this->cart as $i => $line) {
            $existing = $line['modifiers'];
            sort($existing);
            if ($line['product_id'] === $productId && $existing === $modifierIds) {
                $this->cart[$i]['qty']++;

                return;
            }
        }
        $this->cart[] = ['product_id' => $productId, 'qty' => 1, 'modifiers' => $modifierIds];
    }

    private function groupsFor(Product $product)
    {
        $categoryGroups = $product->category ? $product->category->modifierGroups : collect();

        return $product->modifierGroups->concat($categoryGroups)
            ->unique('id')
            ->values();
    }

    /** @return array<int, array<int>> */
    private function selectionByGroup(array $modifierIds): array
    {
        $selection = [];
        foreach (Modifier::query()->whereIn('id', $modifierIds)->get() as $modifier) {
            $selection[$modifier->modifier_group_id][] = $modifier->id;
        }

        return $selection;
    }

    /**
     * Blank discount means "no override" (null): billing may then
     * reissue a voided invoice's historical discount exactly.
     * An explicit "0" is a real override at 0% and bills
     * ordinarily (QA round 3, BLOCKER B — blank previously passed
     * integer 0 and silently bypassed historical reissue).
     */
    private function discountBp(): ?int
    {
        if (trim($this->discountPercent) === '') {
            return null;
        }
        try {
            // Percent with up to 2 decimals maps exactly to basis points.
            return Money::parseDecimal($this->discountPercent)->minor;
        } catch (\InvalidArgumentException) {
            return 0;
        }
    }

    public function cartTotalMinor(): int
    {
        $branch = app(TenantContext::class)->branch();
        $menu = app(MenuService::class);
        $total = 0;
        foreach ($this->cart as $line) {
            $total += $menu->priceLine($branch, $line['product_id'], $line['qty'], $line['modifiers'])['line_total_minor'];
        }

        return $total;
    }

    public function money(int $minor): string
    {
        return Money::of($minor)->format();
    }

    public function render()
    {
        $branch = app(TenantContext::class)->branch();
        $tables = $branch
            ? DiningTable::query()->where('branch_id', $branch->id)->orderBy('name')->get()
            : collect();
        $menu = $branch ? app(MenuService::class)->menuForBranch($branch) : collect();
        $invoice = $this->invoiceId ? Invoice::query()->with('lines')->find($this->invoiceId) : null;
        if ($invoice !== null && (! $this->branchPermitted((int) $invoice->branch_id) || ! $this->canViewBilling())) {
            // Never render another branch's invoice (or any
            // invoice without billing.view), even if the
            // component property was tampered with.
            $invoice = null;
            $this->invoiceId = null;
        }
        $session = $this->sessionId ? TableSession::query()->find($this->sessionId) : null;

        $cartLines = [];
        if ($branch) {
            $menuService = app(MenuService::class);
            foreach ($this->cart as $i => $line) {
                $priced = $menuService->priceLine($branch, $line['product_id'], $line['qty'], $line['modifiers']);
                $cartLines[] = [
                    'index' => $i,
                    'product' => $priced['product'],
                    'qty' => $line['qty'],
                    'modifiers' => $priced['modifiers'],
                    'total' => $priced['line_total_minor'],
                ];
            }
        }

        $pickerGroups = collect();
        $pickerProduct = null;
        if ($this->pickerProductId) {
            $pickerProduct = Product::query()->with('modifierGroups.modifiers', 'category.modifierGroups.modifiers')->find($this->pickerProductId);
            if ($pickerProduct) {
                $pickerGroups = $this->groupsFor($pickerProduct);
            }
        }

        // Outstanding = actual balance, not status (QA round 4
        // P1-1): partially_refunded invoices with money still
        // collectible must never vanish from the cashier flow.
        $openInvoices = $branch
            ? Invoice::query()->where('branch_id', $branch->id)->where('status', '!=', 'voided')->where('balance_minor_cache', '>', 0)->latest('id')->limit(10)->get()
            : collect();
        // Table-scoped outstanding invoices (P2 policy A): EVERY
        // unpaid invoice on the selected table/session, oldest
        // first, never capped — the branch-wide list above is
        // capped at 10 and must not be the only way to reach a
        // table's second invoice.
        $tableInvoices = $session && $this->canViewBilling() && $this->branchPermitted((int) $session->branch_id)
            ? Invoice::query()->where('table_session_id', $session->id)
                ->where('status', '!=', 'voided')
                ->where('balance_minor_cache', '>', 0)
                ->orderBy('id')->get()
            : collect();
        $recentPaid = $branch
            ? Invoice::query()->where('branch_id', $branch->id)->whereIn('status', ['paid', 'partially_refunded', 'refunded'])->latest('id')->limit(5)->get()
            : collect();
        $sessionItems = $session ? $this->billableItems($session) : collect();
        $membership = app(TenantContext::class)->membership();

        return view('livewire.pos.screen', [
            'tables' => $tables,
            'menu' => $menu,
            'invoice' => $invoice,
            'session' => $session,
            'cartLines' => $cartLines,
            'cartTotal' => $this->cartTotalMinor(),
            'pickerProduct' => $pickerProduct,
            'pickerGroups' => $pickerGroups,
            'openInvoices' => $openInvoices,
            'tableInvoices' => $tableInvoices,
            'recentPaid' => $recentPaid,
            'sessionItems' => $sessionItems,
            'canOverride' => in_array($membership?->role, ['owner', 'manager'], true),
            'canCharge' => $this->canCharge(),
            'canViewBilling' => $this->canViewBilling(),
        ]);
    }
}
