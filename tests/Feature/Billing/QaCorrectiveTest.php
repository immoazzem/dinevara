<?php

use App\Modules\Billing\Actions\BillingActions;
use App\Modules\Billing\Models\Invoice;
use App\Modules\Floor\Actions\TableSessionActions;
use App\Modules\Menu\Models\Category;
use App\Modules\Menu\Models\Product;
use App\Modules\Ordering\Actions\OrderActions;
use App\Modules\Ordering\Actions\PlaceOrder;
use App\Modules\Pos\Livewire\PosScreen;
use App\Modules\Tenancy\TenantContext;
use App\Modules\Tenancy\TenantSettings;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

/**
 * QA corrective (2026-12-23): complimentary/zero-price lines on a
 * voided invoice must not break exact residual reissuance
 * ("Undefined array key" in reissueVoidedResidual), on every
 * issuance path, through settlement and session closure.
 */
function qaComplimentary($tenant, $branch): Product
{
    $category = Category::factory()->create(['tenant_id' => $tenant->id]);

    return Product::factory()->create([
        'tenant_id' => $tenant->id, 'category_id' => $category->id,
        'name_en' => 'Complimentary Papad', 'price_minor' => 0, 'station' => 'kitchen',
    ]);
}

function qaAssertExactReissue(Invoice $voided, Invoice $reissued): void
{
    expect($reissued->id)->not->toBe($voided->id)
        ->and($reissued->subtotal_minor)->toBe($voided->subtotal_minor)
        ->and($reissued->discount_minor)->toBe($voided->discount_minor)
        ->and($reissued->service_charge_minor)->toBe($voided->service_charge_minor)
        ->and($reissued->vat_minor)->toBe($voided->vat_minor)
        ->and($reissued->delivery_fee_minor)->toBe($voided->delivery_fee_minor)
        ->and($reissued->total_minor)->toBe($voided->total_minor)
        ->and($reissued->lines->map(fn ($l) => [$l->order_item_id, $l->description_snapshot, $l->qty, $l->unit_price_minor, $l->line_total_minor, $l->discount_minor, $l->vat_minor])->all())
        ->toBe($voided->lines->map(fn ($l) => [$l->order_item_id, $l->description_snapshot, $l->qty, $l->unit_price_minor, $l->line_total_minor, $l->discount_minor, $l->vat_minor])->all())
        // The complimentary zero-price line survives the copy.
        ->and($reissued->lines->where('line_total_minor', 0))->toHaveCount(1);
}

test('voided even-split share with complimentary line reissues exactly and closes', function () {
    [$tenant, $branch, $biryani, , $session] = billingWorld();
    app(TenantSettings::class)->set('billing.vat_rate_bp', 500);
    app(TenantSettings::class)->set('billing.service_charge_bp', 500);
    $free = qaComplimentary($tenant, $branch);
    $order = app(PlaceOrder::class)->execute($branch, [
        ['product_id' => $biryani->id, 'qty' => 1],
        ['product_id' => $free->id, 'qty' => 1],
    ], (string) Str::uuid(), $session);
    serveAllItems($order);

    $billing = app(BillingActions::class);
    $invoices = $billing->splitEvenly($session, 2, discountBp: 1000);
    hardeningPay($branch, $invoices[0]);
    $billing->voidInvoice($invoices[1], 'Guest left', hardeningManager($tenant, $branch));

    $reissued = $billing->issueForSession($session->fresh());
    qaAssertExactReissue($invoices[1]->fresh('lines'), $reissued);
    expect($session->fresh()->hasCompleteFinancialCoverage())->toBeTrue();

    hardeningPay($branch, $reissued);
    expect(app(TableSessionActions::class)->close($session->fresh(), null)->status)->toBe('closed');
});

test('voided item-split group with complimentary line reissues exactly and closes', function () {
    [$tenant, $branch, $biryani, $kebab, $session] = billingWorld();
    app(TenantSettings::class)->set('billing.vat_rate_bp', 500);
    app(TenantSettings::class)->set('billing.service_charge_bp', 500);
    $free = qaComplimentary($tenant, $branch);
    $order = app(PlaceOrder::class)->execute($branch, [
        ['product_id' => $biryani->id, 'qty' => 1],
        ['product_id' => $kebab->id, 'qty' => 1],
        ['product_id' => $free->id, 'qty' => 1],
    ], (string) Str::uuid(), $session);
    serveAllItems($order);
    $items = $order->items->keyBy('product_id');

    $billing = app(BillingActions::class);
    $invoices = $billing->splitByItems($session, [
        [$items[$biryani->id]->id],
        [$items[$kebab->id]->id, $items[$free->id]->id],
    ], discountBp: 1000);
    hardeningPay($branch, $invoices[0]);
    $billing->voidInvoice($invoices[1], 'Guest left', hardeningManager($tenant, $branch));

    $reissued = $billing->issueForSession($session->fresh());
    qaAssertExactReissue($invoices[1]->fresh('lines'), $reissued);
    expect($session->fresh()->hasCompleteFinancialCoverage())->toBeTrue();

    hardeningPay($branch, $reissued);
    expect(app(TableSessionActions::class)->close($session->fresh(), null)->status)->toBe('closed');
});

test('voided single-order invoice with complimentary line reissues exactly and closes', function () {
    [$tenant, $branch, $biryani, , $session] = billingWorld();
    app(TenantSettings::class)->set('billing.vat_rate_bp', 500);
    app(TenantSettings::class)->set('billing.service_charge_bp', 500);
    $free = qaComplimentary($tenant, $branch);
    $order = app(PlaceOrder::class)->execute($branch, [
        ['product_id' => $biryani->id, 'qty' => 1],
        ['product_id' => $free->id, 'qty' => 1],
    ], (string) Str::uuid(), $session);
    serveAllItems($order);

    $billing = app(BillingActions::class);
    $invoice = $billing->issueForOrder($order, discountBp: 1000);
    $billing->voidInvoice($invoice, 'Wrong bill', hardeningManager($tenant, $branch));

    $reissued = $billing->issueForOrder($order->fresh());
    qaAssertExactReissue($invoice->fresh('lines'), $reissued);
    expect($session->fresh()->hasCompleteFinancialCoverage())->toBeTrue();

    hardeningPay($branch, $reissued);
    expect(app(TableSessionActions::class)->close($session->fresh(), null)->status)->toBe('closed');
});

/**
 * CHARACTERIZATION ONLY — P2 discount policy is pending MH's
 * decision (2026-12-23); this test documents CURRENT behaviour
 * with exact figures and must be updated to the chosen policy.
 *
 * Biryani ৳280.00, 10% discount, 5% service, 5% VAT (exclusive):
 * original total ৳277.83, split 2 → ৳138.92 + ৳138.91.
 * Pay share 1, void share 2, add kebab ৳380.00, reissue:
 * current ordinary residual billing charges residual subtotal
 * ৳140.00 + new ৳380.00 = ৳520.00 with NO discount →
 * service ৳26.00, VAT ৳27.30, total ৳573.30. The voided
 * share's ৳14.00 discount (৳15.43 with service+VAT) is lost
 * versus exact-copy + separate new-item invoice (A ৳557.86;
 * recomputed single mixed bill B ৳557.87 — QA round 3 math).
 */
test('characterization: mixed residual and new items currently lose the voided discount', function () {
    [$tenant, $branch, $biryani, $kebab, $session] = billingWorld();
    app(TenantSettings::class)->set('billing.vat_rate_bp', 500);
    app(TenantSettings::class)->set('billing.vat_mode', 'exclusive');
    app(TenantSettings::class)->set('billing.service_charge_bp', 500);
    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $biryani->id, 'qty' => 1]], (string) Str::uuid(), $session);
    serveAllItems($order);

    $billing = app(BillingActions::class);
    $invoices = $billing->splitEvenly($session, 2, discountBp: 1000);
    expect($invoices[0]->total_minor + $invoices[1]->total_minor)->toBe(27783);
    hardeningPay($branch, $invoices[0]);
    $billing->voidInvoice($invoices[1], 'Guest left', hardeningManager($tenant, $branch));

    $second = app(PlaceOrder::class)->execute($branch, [['product_id' => $kebab->id, 'qty' => 1]], (string) Str::uuid(), $session->fresh());
    serveAllItems($second);

    $residual = $billing->issueForSession($session->fresh());
    expect($residual->subtotal_minor)->toBe(52000)
        ->and($residual->discount_minor)->toBe(0)
        ->and($residual->service_charge_minor)->toBe(2600)
        ->and($residual->vat_minor)->toBe(2730)
        ->and($residual->total_minor)->toBe(57330)
        ->and($session->fresh()->hasCompleteFinancialCoverage())->toBeTrue();

    hardeningPay($branch, $residual);
    expect(app(TableSessionActions::class)->close($session->fresh(), null)->status)->toBe('closed');
});

/**
 * QA round 2 (2026-12-23, PR #43 review): issueForOrder() passes
 * both session and order; reissuance scope must prioritize the
 * ORDER when supplied. A voided session invoice mixing chargeable
 * item A (order A) with a complimentary item B (sibling order B)
 * must not be copied into order A's invoice.
 */
test('sibling complimentary line is not copied into a single-order reissue', function () {
    [$tenant, $branch, $biryani, , $session] = billingWorld();
    app(TenantSettings::class)->set('billing.vat_rate_bp', 500);
    app(TenantSettings::class)->set('billing.vat_mode', 'exclusive');
    app(TenantSettings::class)->set('billing.service_charge_bp', 500);
    $free = qaComplimentary($tenant, $branch);

    $orderA = app(PlaceOrder::class)->execute($branch, [['product_id' => $biryani->id, 'qty' => 1]], (string) Str::uuid(), $session);
    $orderB = app(PlaceOrder::class)->execute($branch, [['product_id' => $free->id, 'qty' => 1]], (string) Str::uuid(), $session->fresh());
    serveAllItems($orderA);
    serveAllItems($orderB);
    $freeItemId = $orderB->items->first()->id;

    // Session invoice mixes order A's chargeable item with order
    // B's complimentary item; void it, then bill order A alone.
    $billing = app(BillingActions::class);
    $sessionInvoice = $billing->issueForSession($session->fresh(), discountBp: 1000);
    expect($sessionInvoice->lines->pluck('order_item_id'))->toContain($freeItemId);
    $billing->voidInvoice($sessionInvoice, 'Rebill per order', hardeningManager($tenant, $branch));

    $invoice = $billing->issueForOrder($orderA->fresh());
    // The voided session invoice is not an exact partition of
    // order A's residual, so ordinary residual billing applies:
    // biryani only, no discount, service 5%, VAT 5% exclusive.
    expect($invoice->order_id)->toBe($orderA->id)
        ->and($invoice->lines->pluck('order_item_id')->all())->toBe([$orderA->items->first()->id])
        ->and($invoice->lines->pluck('order_item_id'))->not->toContain($freeItemId)
        ->and($invoice->subtotal_minor)->toBe(28000)
        ->and($invoice->discount_minor)->toBe(0)
        ->and($invoice->service_charge_minor)->toBe(1400)
        ->and($invoice->vat_minor)->toBe(1470)
        ->and($invoice->total_minor)->toBe(30870)
        ->and($session->fresh()->hasCompleteFinancialCoverage())->toBeTrue();

    hardeningPay($branch, $invoice);
    expect(app(TableSessionActions::class)->close($session->fresh(), null)->status)->toBe('closed');
});

test('voided complimentary item is not resurrected by reissuance', function () {
    [$tenant, $branch, $biryani, , $session] = billingWorld();
    app(TenantSettings::class)->set('billing.vat_rate_bp', 500);
    app(TenantSettings::class)->set('billing.vat_mode', 'exclusive');
    app(TenantSettings::class)->set('billing.service_charge_bp', 500);
    $free = qaComplimentary($tenant, $branch);
    $order = app(PlaceOrder::class)->execute($branch, [
        ['product_id' => $biryani->id, 'qty' => 1],
        ['product_id' => $free->id, 'qty' => 1],
    ], (string) Str::uuid(), $session);
    serveAllItems($order);
    $freeItem = $order->items->firstWhere('product_id', $free->id);

    $billing = app(BillingActions::class);
    $invoice = $billing->issueForOrder($order, discountBp: 1000);
    $billing->voidInvoice($invoice, 'Wrong bill', hardeningManager($tenant, $branch));

    // The complimentary item itself is voided after the invoice
    // void: its snapshot line must not come back on the reissue.
    $freeItem->forceFill(['voided_at' => now()])->save();

    $reissued = $billing->issueForOrder($order->fresh());
    expect($reissued->lines->pluck('order_item_id')->all())->toBe([$order->items->firstWhere('product_id', $biryani->id)->id])
        ->and($reissued->subtotal_minor)->toBe(28000)
        ->and($reissued->discount_minor)->toBe(0)
        ->and($reissued->total_minor)->toBe(30870)
        ->and($session->fresh()->hasCompleteFinancialCoverage())->toBeTrue();

    hardeningPay($branch, $reissued);
    expect(app(TableSessionActions::class)->close($session->fresh(), null)->status)->toBe('closed');
});

test('complimentary line from a cancelled sibling order is not copied on session reissue', function () {
    [$tenant, $branch, $biryani, , $session] = billingWorld();
    app(TenantSettings::class)->set('billing.vat_rate_bp', 500);
    app(TenantSettings::class)->set('billing.vat_mode', 'exclusive');
    app(TenantSettings::class)->set('billing.service_charge_bp', 500);
    $free = qaComplimentary($tenant, $branch);

    $orderA = app(PlaceOrder::class)->execute($branch, [['product_id' => $biryani->id, 'qty' => 1]], (string) Str::uuid(), $session);
    $orderB = app(PlaceOrder::class)->execute($branch, [['product_id' => $free->id, 'qty' => 1]], (string) Str::uuid(), $session->fresh());
    serveAllItems($orderA);
    serveAllItems($orderB);
    $freeItemId = $orderB->items->first()->id;

    $billing = app(BillingActions::class);
    $sessionInvoice = $billing->issueForSession($session->fresh(), discountBp: 1000);
    $billing->voidInvoice($sessionInvoice, 'Rebill', hardeningManager($tenant, $branch));

    // Sibling order cancelled after the void: its complimentary
    // line is out of scope and must not be copied.
    $orderB->forceFill(['order_status' => 'cancelled'])->save();

    $invoice = $billing->issueForSession($session->fresh());
    expect($invoice->lines->pluck('order_item_id'))->not->toContain($freeItemId)
        ->and($invoice->subtotal_minor)->toBe(28000)
        ->and($invoice->discount_minor)->toBe(0)
        ->and($invoice->total_minor)->toBe(30870)
        ->and($session->fresh()->hasCompleteFinancialCoverage())->toBeTrue();

    hardeningPay($branch, $invoice);
    expect(app(TableSessionActions::class)->close($session->fresh(), null)->status)->toBe('closed');
});

/**
 * QA round 3 (2026-12-23, PR #43 verdict): BLOCKER A — a genuinely
 * cancelled order must never reach ordinary invoice issuance via
 * issueForOrder(), takeaway or dining, chargeable or complimentary.
 */
test('cancelled takeaway order cannot be billed directly', function () {
    [$tenant, $branch, $biryani] = billingWorld();
    $free = qaComplimentary($tenant, $branch);
    $order = app(PlaceOrder::class)->execute($branch, [
        ['product_id' => $biryani->id, 'qty' => 1],
        ['product_id' => $free->id, 'qty' => 1],
    ], (string) Str::uuid(), null, null, 'pos', 'takeaway');
    app(OrderActions::class)->cancel($order->fresh(), $order->fresh()->version, 'Guest changed mind');

    expect(fn () => app(BillingActions::class)->issueForOrder($order->fresh()))
        ->toThrow(ValidationException::class, 'cancelled')
        ->and(Invoice::query()->where('order_id', $order->id)->count())->toBe(0);
});

test('cancelled dining order cannot be billed directly', function () {
    [$tenant, $branch, $biryani, , $session] = billingWorld();
    $free = qaComplimentary($tenant, $branch);
    $order = app(PlaceOrder::class)->execute($branch, [
        ['product_id' => $biryani->id, 'qty' => 1],
        ['product_id' => $free->id, 'qty' => 1],
    ], (string) Str::uuid(), $session);
    app(OrderActions::class)->cancel($order->fresh(), $order->fresh()->version, 'Guest left');

    expect(fn () => app(BillingActions::class)->issueForOrder($order->fresh()))
        ->toThrow(ValidationException::class, 'cancelled')
        ->and(Invoice::query()->count())->toBe(0)
        // Cancelled items need no coverage; session can close.
        ->and($session->fresh()->hasCompleteFinancialCoverage())->toBeTrue();
});

/**
 * Cancellation is not financial settlement: an order covered by a
 * live (issued/paid) invoice cannot be cancelled until the invoice
 * is voided (unpaid) or refunded (paid). State stays consistent.
 */
test('cancellation after issued invoice requires void first', function () {
    [$tenant, $branch, $biryani, , $session] = billingWorld();
    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $biryani->id, 'qty' => 1]], (string) Str::uuid(), $session);
    serveAllItems($order);
    $billing = app(BillingActions::class);
    $invoice = $billing->issueForSession($session->fresh());

    expect(fn () => app(OrderActions::class)->cancel($order->fresh(), $order->fresh()->version, 'Walkout'))
        ->toThrow(ValidationException::class, 'void')
        ->and($order->fresh()->order_status)->not->toBe('cancelled')
        ->and($invoice->fresh()->status)->toBe('issued');

    $billing->voidInvoice($invoice, 'Guest dispute', hardeningManager($tenant, $branch));
    $cancelled = app(OrderActions::class)->cancel($order->fresh(), $order->fresh()->version, 'Guest dispute');
    expect($cancelled->order_status)->toBe('cancelled')
        ->and(fn () => $billing->issueForOrder($order->fresh()))
        ->toThrow(ValidationException::class, 'cancelled')
        ->and($session->fresh()->hasCompleteFinancialCoverage())->toBeTrue();
});

test('cancellation after paid invoice requires refund first', function () {
    [$tenant, $branch, $biryani, , $session] = billingWorld();
    app(TenantSettings::class)->set('billing.vat_rate_bp', 0);
    app(TenantSettings::class)->set('billing.service_charge_bp', 0);
    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $biryani->id, 'qty' => 1]], (string) Str::uuid(), $session);
    serveAllItems($order);
    $billing = app(BillingActions::class);
    $invoice = $billing->issueForSession($session->fresh());
    hardeningPay($branch, $invoice);

    expect(fn () => app(OrderActions::class)->cancel($order->fresh(), $order->fresh()->version, 'Walkout'))
        ->toThrow(ValidationException::class, 'refund')
        ->and($order->fresh()->order_status)->not->toBe('cancelled')
        ->and($invoice->fresh()->status)->toBe('paid')
        ->and($invoice->fresh()->paid_minor_cache)->toBe($invoice->total_minor);

    $payment = $invoice->fresh()->allocations()->firstOrFail()->payment()->firstOrFail();
    $manager = hardeningManager($tenant, $branch);
    $refund = $billing->requestRefund($payment, $invoice->fresh(), $invoice->total_minor, 'guest_complaint', (string) Str::uuid());
    $billing->approveRefund($refund, $manager);
    $billing->payRefund($refund);
    expect($invoice->fresh()->status)->toBe('refunded');

    $cancelled = app(OrderActions::class)->cancel($order->fresh(), $order->fresh()->version, 'Refunded in full');
    expect($cancelled->order_status)->toBe('cancelled')
        ->and($session->fresh()->hasCompleteFinancialCoverage())->toBeTrue()
        ->and($session->fresh()->hasUnpaidInvoices())->toBeFalse();
});

/**
 * BLOCKER B: POS blank discount = no override (null) so the
 * cashier journey reissues the voided discounted share exactly;
 * explicit "0" is an override and bills ordinarily at 0% discount.
 */
function qaPosVoidedShare(): array
{
    [$tenant, $branch, $biryani, , $session] = billingWorld();
    app(TenantSettings::class)->set('billing.vat_rate_bp', 500);
    app(TenantSettings::class)->set('billing.vat_mode', 'exclusive');
    app(TenantSettings::class)->set('billing.service_charge_bp', 500);
    app(TenantContext::class)->setBranch($branch);
    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $biryani->id, 'qty' => 1]], (string) Str::uuid(), $session);
    serveAllItems($order);
    $billing = app(BillingActions::class);
    $invoices = $billing->splitEvenly($session, 2, discountBp: 1000);
    hardeningPay($branch, $invoices[0]);
    $billing->voidInvoice($invoices[1], 'Guest left', hardeningManager($tenant, $branch));

    return [$tenant, $branch, $session, $invoices[1]];
}

test('pos blank discount reissues voided discounted share exactly', function () {
    [, , $session, $voided] = qaPosVoidedShare();
    $table = $session->table()->firstOrFail();

    Livewire::test(PosScreen::class)
        ->call('selectTable', $table->id)
        ->set('discountPercent', '')
        ->call('bill')
        ->assertSee('issued');

    $reissued = Invoice::query()->where('status', '!=', 'voided')->latest('id')->firstOrFail();
    expect($reissued->id)->not->toBe($voided->id)
        ->and($reissued->subtotal_minor)->toBe($voided->subtotal_minor)
        ->and($reissued->discount_minor)->toBe($voided->discount_minor)
        ->and($reissued->discount_minor)->toBeGreaterThan(0)
        ->and($reissued->service_charge_minor)->toBe($voided->service_charge_minor)
        ->and($reissued->vat_minor)->toBe($voided->vat_minor)
        ->and($reissued->total_minor)->toBe($voided->total_minor);
});

test('pos explicit zero discount overrides historical reissue', function () {
    [, , $session, $voided] = qaPosVoidedShare();
    $table = $session->table()->firstOrFail();

    Livewire::test(PosScreen::class)
        ->call('selectTable', $table->id)
        ->set('discountPercent', '0')
        ->call('bill')
        ->assertSee('issued');

    $invoice = Invoice::query()->where('status', '!=', 'voided')->latest('id')->firstOrFail();
    // Ordinary residual billing: half of 280.00, no discount,
    // service 5%, VAT 5% exclusive.
    expect($invoice->discount_minor)->toBe(0)
        ->and($invoice->subtotal_minor)->toBe(14000)
        ->and($invoice->total_minor)->toBe(15435)
        ->and($invoice->total_minor)->not->toBe($voided->total_minor);
});

/**
 * EDGE: a complimentary item added after the void must appear on
 * the reissued receipt exactly once, without changing the exact
 * historical totals or duplicating the voided zero line.
 */
test('new complimentary item survives exact reissue on the receipt', function () {
    [$tenant, $branch, $biryani, , $session] = billingWorld();
    app(TenantSettings::class)->set('billing.vat_rate_bp', 500);
    app(TenantSettings::class)->set('billing.vat_mode', 'exclusive');
    app(TenantSettings::class)->set('billing.service_charge_bp', 500);
    $free = qaComplimentary($tenant, $branch);
    $order = app(PlaceOrder::class)->execute($branch, [['product_id' => $biryani->id, 'qty' => 1]], (string) Str::uuid(), $session);
    serveAllItems($order);

    $billing = app(BillingActions::class);
    $invoices = $billing->splitEvenly($session, 2, discountBp: 1000);
    hardeningPay($branch, $invoices[0]);
    $billing->voidInvoice($invoices[1], 'Guest left', hardeningManager($tenant, $branch));

    $second = app(PlaceOrder::class)->execute($branch, [['product_id' => $free->id, 'qty' => 1]], (string) Str::uuid(), $session->fresh());
    serveAllItems($second);
    $freeItemId = $second->items->first()->id;

    $reissued = $billing->issueForSession($session->fresh());
    expect($reissued->total_minor)->toBe($invoices[1]->total_minor)
        ->and($reissued->discount_minor)->toBe($invoices[1]->discount_minor)
        ->and($reissued->lines->where('order_item_id', $freeItemId))->toHaveCount(1)
        ->and($reissued->lines->firstWhere('order_item_id', $freeItemId)->line_total_minor)->toBe(0)
        ->and($reissued->lines->firstWhere('order_item_id', $freeItemId)->description_snapshot)->toBe('Complimentary Papad')
        ->and($session->fresh()->hasCompleteFinancialCoverage())->toBeTrue();

    hardeningPay($branch, $reissued);
    expect(app(TableSessionActions::class)->close($session->fresh(), null)->status)->toBe('closed');
});
