<!DOCTYPE html>
<html lang="bn">
<head>
<meta charset="utf-8">
<title>Receipt #{{ $invoice->invoice_no }}</title>
<style>
  body { font-family: -apple-system, 'Helvetica Neue', Arial, sans-serif; color:#1d1d1f; margin:0; }
  .receipt { width: 300px; margin: 24px auto; padding: 20px; border:1px solid #e5e5ea; border-radius:12px; }
  h1 { font-size:20px; margin:0; text-align:center; }
  .sub { text-align:center; color:#6e6e73; font-size:12px; margin:4px 0 14px; }
  table { width:100%; border-collapse:collapse; font-size:13px; }
  td { padding:3px 0; } .r { text-align:right; }
  .totals { border-top:1px dashed #c7c7cc; margin-top:10px; padding-top:8px; }
  .grand { font-size:16px; font-weight:700; border-top:1px solid #1d1d1f; padding-top:6px; }
  .foot { text-align:center; color:#6e6e73; font-size:12px; margin-top:16px; }
  @media print { .receipt { border:0; margin:0; width:80mm; } }
</style>
</head>
<body>
<div class="receipt">
  <h1>{{ $invoice->tenant_name_snapshot }}</h1>
  <div class="sub">{{ $invoice->branch_name_snapshot }}<br>
  Invoice #{{ $invoice->invoice_no }} · {{ $invoice->issued_at->format('d M Y, h:i A') }}</div>
  <table>
    @foreach ($invoice->lines as $line)
      <tr><td>{{ $line->qty }} × {{ $line->description_snapshot }}</td><td class="r">{{ \App\Support\Money::of($line->line_total_minor)->format() }}</td></tr>
      @foreach ($line->modifiers_snapshot ?? [] as $modifier)
        <tr><td style="padding-left:14px; color:#3a3a3c;">+ {{ $modifier['name_en'] }}</td><td class="r" style="color:#3a3a3c;">{{ \App\Support\Money::of($modifier['price_delta_minor'])->format() }}</td></tr>
      @endforeach
    @endforeach
  </table>
  <table class="totals">
    <tr><td>Subtotal</td><td class="r">{{ \App\Support\Money::of($invoice->subtotal_minor)->format() }}</td></tr>
    @if ($invoice->discount_minor > 0)<tr><td>Discount</td><td class="r">−{{ \App\Support\Money::of($invoice->discount_minor)->format() }}</td></tr>@endif
    @if ($invoice->service_charge_minor > 0)<tr><td>Service charge</td><td class="r">{{ \App\Support\Money::of($invoice->service_charge_minor)->format() }}</td></tr>@endif
    <tr><td>VAT ({{ $invoice->vat_rate_snapshot / 100 }}%{{ $invoice->vat_mode_snapshot === 'inclusive' ? ', included' : '' }})</td><td class="r">{{ \App\Support\Money::of($invoice->vat_minor)->format() }}</td></tr>
    <tr class="grand"><td>Total</td><td class="r">{{ \App\Support\Money::of($invoice->total_minor)->format() }}</td></tr>
    <tr><td>Paid</td><td class="r">{{ \App\Support\Money::of($invoice->paid_minor_cache)->format() }}</td></tr>
    @foreach ($invoice->allocations as $allocation)
      <tr><td>{{ ucfirst($allocation->payment->method) }}@if ($allocation->payment->tendered_minor !== null) · tendered {{ \App\Support\Money::of($allocation->payment->tendered_minor)->format() }}@endif</td><td class="r">{{ \App\Support\Money::of($allocation->amount_minor)->format() }}</td></tr>
      @if ($allocation->payment->change_minor)
      <tr><td>Change</td><td class="r">{{ \App\Support\Money::of($allocation->payment->change_minor)->format() }}</td></tr>
      @endif
    @endforeach
    @if ($invoice->netCreditAppliedMinor() > 0)<tr><td>Credit applied</td><td class="r">{{ \App\Support\Money::of($invoice->netCreditAppliedMinor())->format() }}</td></tr>@endif
    @if ($invoice->netWrittenOffMinor() > 0)<tr><td>Written off</td><td class="r">{{ \App\Support\Money::of($invoice->netWrittenOffMinor())->format() }}</td></tr>@endif
    <tr><td>Balance</td><td class="r">{{ \App\Support\Money::of($invoice->balance_minor_cache)->format() }}</td></tr>
  </table>
  <div class="foot">{{ $invoice->receipt_footer_snapshot ?? 'ধন্যবাদ! আবার আসবেন।' }}</div>
</div>
<script>window.print()</script>
</body>
</html>
