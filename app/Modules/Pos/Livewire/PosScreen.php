<?php

namespace App\Modules\Pos\Livewire;

use App\Modules\Billing\Actions\BillingActions;
use App\Modules\Billing\Actions\CashActions;
use App\Modules\Billing\Models\CashRegister;
use App\Modules\Billing\Models\CashRegisterSession;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Floor\Actions\TableSessionActions;
use App\Modules\Floor\Models\DiningTable;
use App\Modules\Floor\Models\TableSession;
use App\Modules\Menu\Services\MenuService;
use App\Modules\Ordering\Actions\PlaceOrder;
use App\Modules\Tenancy\TenantContext;
use App\Support\Money;
use Illuminate\Support\Str;
use Livewire\Attributes\Layout;
use Livewire\Component;

/**
 * Touch-friendly POS (P1-07): pick a table, build the order from the
 * branch menu, fire to kitchen, bill and take payment. All pricing is
 * server-side via MenuService/PlaceOrder/BillingActions.
 */
#[Layout('layouts.staff')]
class PosScreen extends Component
{
    public ?int $tableId = null;

    public ?int $sessionId = null;

    /** @var array<int, array{product_id: int, qty: int, modifiers: array<int>}> */
    public array $cart = [];

    public string $idempotencyKey = '';

    public ?int $lastOrderId = null;

    public ?int $invoiceId = null;

    public string $payMethod = 'cash';

    public string $tendered = '';

    public string $message = '';

    public function mount(): void
    {
        $this->idempotencyKey = (string) Str::uuid();

        $context = app(TenantContext::class);
        if (! $context->branch()) {
            $membership = $context->membership();
            $branch = $membership?->branch()->first()
                ?? $context->get()?->branches()->first();
            if ($branch) {
                $context->setBranch($branch);
            }
        }
    }

    public function selectTable(int $tableId): void
    {
        $table = DiningTable::query()->findOrFail($tableId);
        $this->tableId = $table->id;
        $session = $table->activeSession();
        if (! $session) {
            $session = app(TableSessionActions::class)->open($table, 2, app(TenantContext::class)->membership());
        }
        $this->sessionId = $session->id;
        $this->cart = [];
        $this->invoiceId = null;
        $this->lastOrderId = null;
        $this->idempotencyKey = (string) Str::uuid();
        $this->message = '';
    }

    public function addProduct(int $productId): void
    {
        foreach ($this->cart as $i => $line) {
            if ($line['product_id'] === $productId && $line['modifiers'] === []) {
                $this->cart[$i]['qty']++;

                return;
            }
        }
        $this->cart[] = ['product_id' => $productId, 'qty' => 1, 'modifiers' => []];
    }

    public function changeQty(int $index, int $delta): void
    {
        $this->cart[$index]['qty'] += $delta;
        if ($this->cart[$index]['qty'] < 1) {
            unset($this->cart[$index]);
            $this->cart = array_values($this->cart);
        }
    }

    public function placeOrder(): void
    {
        $branch = app(TenantContext::class)->branch();
        $session = $this->sessionId ? TableSession::query()->find($this->sessionId) : null;

        $order = app(PlaceOrder::class)->execute(
            $branch,
            array_values($this->cart),
            $this->idempotencyKey,
            $session,
            app(TenantContext::class)->membership(),
        );

        $this->lastOrderId = $order->id;
        $this->cart = [];
        $this->idempotencyKey = (string) Str::uuid();
        $this->message = 'Order #'.$order->id.' fired to kitchen.';
    }

    public function bill(): void
    {
        $session = TableSession::query()->findOrFail($this->sessionId);
        app(TableSessionActions::class)->requestBill($session, app(TenantContext::class)->membership());
        $invoice = app(BillingActions::class)->issueForSession($session->fresh());
        $this->invoiceId = $invoice->id;
        $this->message = 'Invoice #'.$invoice->invoice_no.' issued: '.$this->money($invoice->total_minor);
    }

    public function pay(): void
    {
        $branch = app(TenantContext::class)->branch();
        $invoice = Invoice::query()->findOrFail($this->invoiceId);
        $tendered = $this->payMethod === 'cash' && $this->tendered !== ''
            ? (int) round(((float) $this->tendered) * 100)
            : null;

        app(BillingActions::class)->recordPayment(
            $branch,
            $this->payMethod,
            $invoice->balance_minor_cache,
            [$invoice->id => $invoice->balance_minor_cache],
            (string) Str::uuid(),
            app(TenantContext::class)->membership(),
            $tendered,
        );

        app(TableSessionActions::class)->close(
            TableSession::query()->findOrFail($this->sessionId),
            app(TenantContext::class)->membership(),
        );

        $this->message = 'Paid. Table closed.';
        $this->sessionId = null;
        $this->tableId = null;
        $this->invoiceId = null;
    }

    public function openRegister(): void
    {
        $branch = app(TenantContext::class)->branch();
        $register = CashRegister::query()->where('branch_id', $branch->id)->first()
            ?? CashRegister::create(['tenant_id' => $branch->tenant_id, 'branch_id' => $branch->id, 'name' => 'Counter']);
        app(CashActions::class)->openRegister($register, 100000, app(TenantContext::class)->membership());
        $this->message = 'Cash register opened with ৳1,000 float.';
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
        $registerOpen = $branch
            ? CashRegisterSession::query()->where('branch_id', $branch->id)->where('status', 'open')->exists()
            : false;
        $invoice = $this->invoiceId ? Invoice::query()->with('lines')->find($this->invoiceId) : null;
        $cartLines = [];
        if ($branch) {
            $menuService = app(MenuService::class);
            foreach ($this->cart as $i => $line) {
                $priced = $menuService->priceLine($branch, $line['product_id'], $line['qty'], $line['modifiers']);
                $cartLines[] = ['index' => $i, 'product' => $priced['product'], 'qty' => $line['qty'], 'total' => $priced['line_total_minor']];
            }
        }

        return view('livewire.pos.screen', [
            'tables' => $tables,
            'menu' => $menu,
            'registerOpen' => $registerOpen,
            'invoice' => $invoice,
            'cartLines' => $cartLines,
            'cartTotal' => $this->cartTotalMinor(),
        ]);
    }
}
