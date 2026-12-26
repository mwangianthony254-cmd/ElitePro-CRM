@php
  $money = fn ($v) => number_format($v, 2);
  $cols = ['gross' => 'Gross pay', 'nssf' => 'NSSF', 'pension' => 'Pension', 'shif' => 'SHIF', 'housing' => 'Housing Levy', 'mortgage' => 'Mortgage interest', 'taxable' => 'Taxable pay', 'tax' => 'Tax before relief', 'relief' => 'Personal relief', 'insurance_relief' => 'Insurance relief', 'paye' => 'PAYE'];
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
  <div class="brand">Salons Assured Kenya Limited</div>
  <h1>Pay and tax summary for {{ $year }}</h1>
  <div class="muted">{{ $p['name'] }}@if($p['kra_pin']), KRA PIN {{ $p['kra_pin'] }}@endif &middot; All amounts in Kenya shillings</div>
  <table style="margin-top: 16px">
    <thead><tr><th>Month</th>@foreach ($cols as $name)<th class="n" style="white-space: normal">{{ $name }}</th>@endforeach</tr></thead>
    @foreach ($slips as $s)<tr><td>{{ \Illuminate\Support\Carbon::parse($s->run->month.'-01')->format('F') }}</td>@foreach ($cols as $k => $name)<td class="n">{{ $money($s->$k) }}</td>@endforeach</tr>@endforeach
    <tr class="total"><td>Total</td>@foreach ($cols as $k => $name)<td class="n">{{ $money($slips->sum($k)) }}</td>@endforeach</tr>
  </table>
  <p class="muted">These are the figures needed for KRA's P9 form. This page is not the official P9.</p>
</body>
</html>
