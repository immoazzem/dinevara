<!DOCTYPE html>
<html lang="bn">
<head>
<meta charset="utf-8">
<title>KOT #{{ $ticket->id }}</title>
<style>
  body { font-family: -apple-system, 'Helvetica Neue', Arial, sans-serif; color:#1d1d1f; margin:0; }
  .kot { width: 300px; margin: 24px auto; padding: 20px; border:1px solid #e5e5ea; border-radius:12px; }
  h1 { font-size:18px; margin:0; } .sub { color:#6e6e73; font-size:12px; margin:4px 0 12px; }
  .item { font-size:16px; padding:6px 0; border-bottom:1px dashed #e5e5ea; }
  .note { color:#b25000; font-size:13px; }
  @media print { .kot { border:0; margin:0; width:80mm; } }
</style>
</head>
<body>
<div class="kot">
  <h1>KOT · {{ ucfirst($ticket->station) }}</h1>
  <div class="sub">Order #{{ $ticket->order_id }} · {{ $ticket->tableSession?->table?->name ?? 'Takeaway' }} · {{ $ticket->fired_at?->format('h:i A') }}</div>
  @foreach ($ticket->items as $item)
    <div class="item">{{ $item->qty }} × {{ $item->orderItem->name_snapshot_bn }}
      @foreach ($item->orderItem->modifiers as $modifier)
        <div class="note" style="font-weight:700;">+ {{ $modifier->displayName() }}</div>
      @endforeach
      @if ($item->orderItem->note)<div class="note">{{ $item->orderItem->note }}</div>@endif
    </div>
  @endforeach
</div>
<script>window.print()</script>
</body>
</html>
