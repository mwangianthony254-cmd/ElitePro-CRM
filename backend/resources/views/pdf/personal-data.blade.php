<!doctype html>
<html>
<head>
<meta charset="utf-8">
<style>
  @page { margin: 22mm 18mm; }
  body { font-family: DejaVu Sans, sans-serif; font-size: 10px; color: #0f2041; line-height: 1.5; }
  h1 { font-family: DejaVu Sans, sans-serif; font-size: 24px; font-weight: normal; margin: 0 0 4px; }
  h2 { font-family: DejaVu Sans, sans-serif; font-size: 15px; font-weight: normal; margin: 22px 0 8px; border-bottom: 1px solid #c6818e; padding-bottom: 4px; }
  .brand { color: #9c465b; margin-bottom: 18px; }
  .muted { color: #56657a; }
  table { width: 100%; border-collapse: collapse; margin-bottom: 8px; border-bottom: 1px solid #e6e9ee; }
  td { vertical-align: top; padding: 2px 6px 2px 0; }
  td.k { width: 30%; color: #56657a; }
</style>
</head>
<body>
  <div class="brand">Salons Assured Kenya Limited</div>
  <h1>Your personal data</h1>
  <div class="muted">Prepared for {{ $person }} &middot; Request {{ $request }} &middot; {{ $prepared_on }}</div>
  <p>This is the personal data held about you in our operations system. Files are listed by name; ask us if you would like copies.</p>
  @foreach ($data as $section)
    <h2>{{ $section['title'] }}</h2>
    @foreach ($section['rows'] as $row)
      <table>
        @foreach ($row as $k => $v)
          @if ($v !== null && $v !== '')<tr><td class="k">{{ $k }}</td><td>{!! nl2br(e($v)) !!}</td></tr>@endif
        @endforeach
      </table>
    @endforeach
  @endforeach
</body>
</html>
