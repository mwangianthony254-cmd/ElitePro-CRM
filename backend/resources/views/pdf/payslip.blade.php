@php
  $money = fn ($v) => number_format($v, 2);
  $off = ['unpaid', 'pension', 'advance', 'third_party'];
  $in = array_filter($s->lines, fn ($l) => ! in_array($l['kind'], $off, true));
  $out = array_filter($s->lines, fn ($l) => in_array($l['kind'], ['pension', 'advance', 'third_party'], true));
  $unpaid = array_filter($s->lines, fn ($l) => $l['kind'] === 'unpaid');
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
  <h1>Payslip for {{ $month }}</h1>
  <div class="muted">{{ $s->code }} &middot; All amounts in Kenya shillings</div>
  <table style="margin-top: 14px">
    <tr><td><span class="muted">Name</span><br>{{ $p['name'] }}</td><td><span class="muted">Job title</span><br>{{ $p['job_title'] ?? '-' }}</td><td><span class="muted">Staff number</span><br>{{ $p['code'] }}</td><td><span class="muted">{{ $r->paid_on ? 'Paid on' : 'To be paid on' }}</span><br>{{ ($r->paid_on ?? $r->pay_on)->format('j F Y') }}</td></tr>
    <tr><td><span class="muted">KRA PIN</span><br>{{ $p['kra_pin'] ?? '-' }}</td><td><span class="muted">NSSF number</span><br>{{ $p['nssf_no'] ?? '-' }}</td><td><span class="muted">SHA number</span><br>{{ $p['shif_no'] ?? '-' }}</td><td><span class="muted">Paid to</span><br>{{ $p['pay_account'] ? 'Account ending '.mb_substr($p['pay_account'], -4) : '-' }}</td></tr>
  </table>

  <h2>Pay</h2>
  <table>
    @foreach ($in as $l)<tr><td>{{ $l['name'] }}@if(in_array($l['kind'], ['reimbursement', 'commission_untaxed'], true)) <span class="muted">(not taxed)</span>@endif</td><td class="n">{{ $money($l['amount']) }}</td></tr>@endforeach
    @foreach ($unpaid as $l)<tr><td>{{ $l['name'] }}</td><td class="n">-{{ $money($l['amount']) }}</td></tr>@endforeach
    <tr class="total"><td>Total pay</td><td class="n">{{ $money($s->gross + $s->expenses_repaid) }}</td></tr>
  </table>

  <h2>Deductions</h2>
  <table>
    <tr><td>PAYE</td><td class="n">{{ $money($s->paye) }}</td></tr>
    <tr><td>NSSF</td><td class="n">{{ $money($s->nssf) }}</td></tr>
    <tr><td>Social Health Insurance Fund (SHIF)</td><td class="n">{{ $money($s->shif) }}</td></tr>
    <tr><td>Affordable Housing Levy</td><td class="n">{{ $money($s->housing) }}</td></tr>
    @foreach ($out as $l)<tr><td>{{ $l['name'] }}</td><td class="n">{{ $money($l['amount']) }}</td></tr>@endforeach
    <tr class="total"><td>Total deductions</td><td class="n">{{ $money($s->gross + $s->expenses_repaid - $s->net) }}</td></tr>
  </table>

  <table style="margin-top: 16px"><tr class="total" style="font-size: 13px"><td>Net pay</td><td class="n">{{ $money($s->net) }}</td></tr></table>

  <h2>How PAYE was worked out</h2>
  <table>
    <tr><td>Pay subject to tax, after NSSF, pension, SHIF, Housing Levy{{ $s->mortgage > 0 ? ' and mortgage interest' : '' }}</td><td class="n">{{ $money($s->taxable) }}</td></tr>
    <tr><td>Tax on that amount</td><td class="n">{{ $money($s->tax) }}</td></tr>
    <tr><td>Personal relief</td><td class="n">-{{ $money($s->relief) }}</td></tr>
    @if ($s->insurance_relief > 0)<tr><td>Insurance relief</td><td class="n">-{{ $money($s->insurance_relief) }}</td></tr>@endif
    <tr class="total"><td>PAYE</td><td class="n">{{ $money($s->paye) }}</td></tr>
  </table>
  <p class="muted">The company also pays {{ $money($s->nssf_employer) }} to NSSF and {{ $money($s->housing_employer) }} in Affordable Housing Levy for you. These are not taken from your pay.</p>
</body>
</html>
