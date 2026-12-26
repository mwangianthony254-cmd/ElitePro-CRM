@php $money = fn ($v) => number_format($v, 2); @endphp
<!doctype html>
<html>
<head>
<meta charset="utf-8">
<style>
  @page { margin: 22mm 18mm; }
  body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #0f2041; line-height: 1.5; }
  h1 { font-family: DejaVu Sans, sans-serif; font-size: 22px; font-weight: normal; margin: 0 0 4px; }
  h2 { font-family: DejaVu Sans, sans-serif; font-size: 14px; font-weight: normal; margin: 22px 0 8px; border-bottom: 1px solid #c6818e; padding-bottom: 4px; }
  .brand { color: #9c465b; margin-bottom: 18px; }
  .muted { color: #56657a; }
  table { width: 100%; border-collapse: collapse; }
  th { text-align: left; font-size: 9px; color: #56657a; border-bottom: 1px solid #c9d0da; padding: 4px 6px 4px 0; }
  td { vertical-align: top; padding: 5px 6px 5px 0; border-bottom: 1px solid #e6e9ee; }
  .n { text-align: right; white-space: nowrap; }
  .total td { font-weight: bold; }
  tr { page-break-inside: avoid; }
</style>
</head>
<body>
  <div class="brand">Salons Assured Kenya Limited</div>
  <h1>{{ $title }}</h1>
  <div class="muted">{{ $name }}@if($pin), KRA PIN {{ $pin }}@endif &middot; All amounts in Kenya shillings &middot; Printed {{ now()->format('j F Y') }}</div>

  @forelse ($payouts as $p)
    <h2>{{ $p->code }}, {{ $p->paid_on ? 'paid '.$p->paid_on->format('j F Y') : ($p->status === 'cancelled' ? 'cancelled' : 'not paid yet') }}</h2>
    <table>
      <thead><tr><th style="width: 16%">Date</th><th>For</th><th style="width: 28%">Client</th><th class="n" style="width: 18%">Amount</th></tr></thead>
      @foreach ($p->earnings as $e)
        <tr><td>{{ $e->earned_on->format('j M Y') }}</td><td>{{ $e->description }}@if($e->rate) <span class="muted">({{ rtrim(rtrim(number_format($e->rate, 2), '0'), '.') }}% of {{ $money($e->base) }})</span>@endif @unless($e->taxable)<span class="muted">(no tax)</span>@endunless</td><td>{{ $e->client?->name }}</td><td class="n">{{ $money($e->amount) }}</td></tr>
      @endforeach
      <tr class="total"><td colspan="3">Total</td><td class="n">{{ $money($p->gross) }}</td></tr>
      <tr><td colspan="3">Withholding tax @if($p->tax > 0) at {{ rtrim(rtrim(number_format($p->tax_rate, 2), '0'), '.') }}% of {{ $money($p->tax_base) }}@if($p->tax_base > $p->taxable) <span class="muted">(includes earlier payments this month that were not taxed)</span>@endif @else <span class="muted">(none on this payment)</span>@endif</td><td class="n">-{{ $money($p->tax) }}</td></tr>
      <tr class="total"><td colspan="3">{{ $p->paid_on ? 'Paid to you' : 'To be paid' }}@if($p->reference) <span class="muted" style="font-weight: normal">({{ ['mpesa' => 'M-Pesa', 'bank_transfer' => 'bank transfer', 'cash' => 'cash'][$p->method] ?? 'other' }}, {{ $p->reference }})</span>@endif</td><td class="n">{{ $money($p->net) }}</td></tr>
    </table>
    @if ($p->tax > 0 && $p->paid_on)
      <p class="muted">@if($p->remittance)Tax paid to KRA on {{ $p->remittance->paid_on->format('j F Y') }}@if($p->certificate_no), certificate {{ $p->certificate_no }}@endif.@else Tax not yet paid to KRA.@endif</p>
    @endif
  @empty
    <p>No payments in this period.</p>
  @endforelse

  @if ($summary)
    <h2>Totals for the period</h2>
    <table>
      <tr><td>Earned and paid</td><td class="n">{{ $money($payouts->sum('gross')) }}</td></tr>
      <tr><td>Withholding tax</td><td class="n">-{{ $money($payouts->sum('tax')) }}</td></tr>
      <tr class="total"><td>Received</td><td class="n">{{ $money($payouts->sum('net')) }}</td></tr>
      <tr><td>Still owed today, before tax</td><td class="n">{{ $money($summary['outstanding']) }}</td></tr>
    </table>
  @endif
</body>
</html>
