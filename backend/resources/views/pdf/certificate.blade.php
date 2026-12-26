<!doctype html>
<html>
<head>
<meta charset="utf-8">
<style>
  @page { size: A4 landscape; margin: 14mm; }
  body { font-family: DejaVu Sans, sans-serif; color: #0f2041; text-align: center; }
  .frame { border: 2px solid #c6818e; padding: 16mm 20mm 10mm; height: 150mm; }
  .brand { color: #9c465b; font-size: 15px; }
  h1 { font-size: 34px; font-weight: normal; margin: 10mm 0 8mm; }
  .name { font-size: 30px; margin: 5mm 0; }
  .course { font-size: 20px; margin: 4mm 0; }
  .muted { color: #56657a; font-size: 12px; }
</style>
</head>
<body>
  <div class="frame">
    <div class="brand">Salons Assured Kenya Limited</div>
    <h1>Certificate of completion</h1>
    <div>This certifies that</div>
    <div class="name">{{ $e->name }}</div>
    <div>has met the standard for</div>
    <div class="course">{{ $e->course->title }}</div>
    @if ($e->training?->client)<div class="muted">Trained with {{ $e->training->client->name }}</div>@endif
    <p style="margin-top: 14mm">{{ $e->certified_at->format('j F Y') }}</p>
    <div class="muted">Certificate {{ $e->certificate_no }}@if ($e->certificate_expires_on), valid until {{ $e->certificate_expires_on->format('j F Y') }}@endif</div>
  </div>
</body>
</html>
