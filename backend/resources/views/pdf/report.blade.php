@php $show = fn ($v, $f) => App\Services\ReportFile::text($v, $f); $right = fn ($f) => ! in_array($f, ['text', 'label', 'date', 'month'], true); @endphp
<!doctype html>
<html>
<head>
<meta charset="utf-8">
<style>
  @page { margin: 16mm 15mm; }
  body { font-family: DejaVu Sans, sans-serif; font-size: 9px; color: #0f2041; line-height: 1.45; }
  h1 { font-size: 21px; font-weight: normal; margin: 0 0 4px; }
  h2 { font-size: 13px; font-weight: normal; margin: 18px 0 6px; border-bottom: 1px solid #c6818e; padding-bottom: 3px; page-break-after: avoid; }
  .brand { color: #9c465b; margin-bottom: 14px; }
  .muted { color: #56657a; }
  table { width: 100%; border-collapse: collapse; }
  th { text-align: left; font-size: 8px; color: #56657a; border-bottom: 1px solid #c9d0da; padding: 3px 6px 3px 0; vertical-align: bottom; }
  td { vertical-align: top; padding: 4px 6px 4px 0; border-bottom: 1px solid #e6e9ee; }
  .n { text-align: right; }
  .total td { font-weight: bold; }
  .figures td { width: 25%; border: 0; padding: 5px 10px 5px 0; }
  .figures b { display: block; font-size: 14px; font-weight: normal; }
  tr { page-break-inside: avoid; }
</style>
</head>
<body>
  <div class="brand">Salons Assured Kenya Limited</div>
  <h1>{{ $r['title'] }}</h1>
  <div class="muted">{{ $show($r['from'], 'date') }}@if($r['from'] !== $r['to']) to {{ $show($r['to'], 'date') }}@endif @foreach ($r['filters'] as $f) &middot; {{ $f['name'] }}: {{ $f['value'] }} @endforeach &middot; Amounts in Kenya shillings &middot; Made on {{ now()->format('j F Y, H:i') }}</div>

  @foreach ($r['parts'] as $p)
    <h2>{{ $p['title'] }}</h2>
    @isset ($p['figures'])
      <table class="figures">
        @foreach (array_chunk($p['figures'], 4) as $line)
          <tr>@foreach ($line as $f)<td><span class="muted">{{ $f['name'] }}</span><b>{{ $f['value'] === null ? 'No data' : $show($f['value'], $f['format']) }}</b></td>@endforeach @for ($i = count($line); $i < 4; $i++)<td></td>@endfor</tr>
        @endforeach
      </table>
    @else
      @if ($p['rows'])
        <table>
          <thead><tr>@foreach ($p['columns'] as $c)<th @class(['n' => $right($c[1])])>{{ $c[0] }}</th>@endforeach</tr></thead>
          @foreach ($p['rows'] as $row)
            <tr>@foreach ($row as $i => $v)<td @class(['n' => $right($p['columns'][$i][1])])>{{ $show($v, $p['columns'][$i][1]) }}</td>@endforeach</tr>
          @endforeach
          @if ($p['total'])
            <tr class="total">@foreach ($p['total'] as $i => $v)<td @class(['n' => $right($p['columns'][$i][1])])>{{ $i === 0 ? 'Total' : $show($v, $p['columns'][$i][1]) }}</td>@endforeach</tr>
          @endif
        </table>
      @else
        <p class="muted">Nothing in this period.</p>
      @endif
    @endisset
  @endforeach

  @foreach ($r['notes'] as $n)<p class="muted">{{ $n }}</p>@endforeach
</body>
</html>
