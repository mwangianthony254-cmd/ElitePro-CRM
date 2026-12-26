@php
  $money = fn ($v) => number_format($v, 2);
  $number = fn ($v) => rtrim(rtrim(number_format($v, 2), '0'), '.');
  $to = $q->recipient();
@endphp
<!doctype html>
<html>
<head>
<meta charset="utf-8">
<style>
  @page { margin: 20mm 18mm; }
  body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #0f2041; line-height: 1.5; }
  h1 { font-size: 22px; font-weight: normal; margin: 0 0 4px; }
  h2 { font-size: 14px; font-weight: normal; margin: 20px 0 6px; border-bottom: 1px solid #c6818e; padding-bottom: 4px; }
  .brand { color: #9c465b; margin-bottom: 16px; }
  .muted { color: #56657a; }
  table { width: 100%; border-collapse: collapse; }
  th { text-align: left; font-size: 9px; color: #56657a; border-bottom: 1px solid #c9d0da; padding: 4px 6px 4px 0; vertical-align: bottom; }
  td { vertical-align: top; padding: 4px 6px 4px 0; border-bottom: 1px solid #e6e9ee; }
  .n { text-align: right; white-space: nowrap; }
  .total td { font-weight: bold; }
  tr { page-break-inside: avoid; }
</style>
</head>
<body>
  <div class="brand">Salons Assured Kenya Limited @if (array_filter($company)) <br><span class="muted">{{ implode(' · ', array_filter($company)) }}</span>@endif</div>
  <h1>Quotation {{ $q->code }}</h1>
  <div style="font-size: 13px">{{ $q->title }}</div>
  <table style="margin-top: 14px">
    <tr><td><span class="muted">For</span><br>{{ $q->business() }}@if ($to['name']) <br>{{ $to['name'] }}@endif</td><td><span class="muted">Service</span><br>{{ $q->serviceCategory->name }}</td><td><span class="muted">Date</span><br>{{ ($q->sent_at ?? $q->created_at)->format('j F Y') }}</td><td><span class="muted">Valid until</span><br>{{ $q->valid_until->format('j F Y') }}</td></tr>
  </table>
  @if ($q->scope)<h2>What we will do</h2><div>{!! nl2br(e($q->scope)) !!}</div>@endif

  <h2>Price in Kenya shillings</h2>
  <table>
    <thead><tr><th>Item</th><th class="n">Quantity</th><th class="n">Unit price</th><th class="n">Amount</th></tr></thead>
    @foreach ($q->items as $i)<tr><td>{{ $i->description }}</td><td class="n">{{ $number($i->quantity) }}</td><td class="n">{{ $money($i->unit_price) }}</td><td class="n">{{ $money($i->amount) }}</td></tr>@endforeach
    @if ($q->discount > 0)<tr><td colspan="3">Discount</td><td class="n">-{{ $money($q->discount) }}</td></tr>@endif
    @if ($q->tax_rate > 0)<tr><td colspan="3">Before VAT</td><td class="n">{{ $money($q->net()) }}</td></tr><tr><td colspan="3">VAT at {{ $number($q->tax_rate) }}%</td><td class="n">{{ $money($q->tax) }}</td></tr>@endif
    <tr class="total" style="font-size: 12px"><td colspan="3">Total</td><td class="n">{{ $money($q->total) }}</td></tr>
  </table>
  @if ($q->deposit_percent)<p>A deposit of {{ $number($q->deposit_percent) }}%, KES {{ $money($q->total * $q->deposit_percent / 100) }}, is due before the work starts.</p>@endif
  @if ($q->terms)<h2>Terms</h2><div>{!! nl2br(e($q->terms)) !!}</div>@endif
  @if ($q->status === 'accepted')<h2>Accepted</h2><p>Accepted by {{ $q->answered_by }} for {{ $q->business() }} on {{ $q->answered_at->format('j F Y, g:i A') }}.</p>@endif
  @if (in_array($q->status, ['draft', 'pending_approval', 'withdrawn', 'replaced'], true))<p class="muted">{{ in_array($q->status, ['draft', 'pending_approval'], true) ? 'Draft. Not approved and not an offer.' : 'This quotation is no longer valid.' }}</p>@endif
</body>
</html>
