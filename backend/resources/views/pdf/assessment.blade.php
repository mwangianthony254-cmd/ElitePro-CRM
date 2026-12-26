@php
  $names = ['people' => 'People', 'systems' => 'Systems', 'growth' => 'Growth', 'client_experience' => 'Client experience'];
  $risks = $a->improvementPlans->where('priority', 'high');
@endphp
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
  table { width: 100%; border-collapse: collapse; }
  th { text-align: left; font-size: 9px; color: #56657a; border-bottom: 1px solid #c9d0da; padding: 4px 6px 4px 0; }
  td { vertical-align: top; padding: 6px 6px 6px 0; border-bottom: 1px solid #e6e9ee; }
  tr { page-break-inside: avoid; }
  .track { background: #e6e9ee; height: 7px; width: 100%; }
  .fill { background: #0f2041; height: 7px; }
  .overall { font-size: 30px; }
</style>
</head>
<body>
  <div class="brand">Salons Assured Kenya Limited</div>
  <h1>{{ $a->title }}</h1>
  <div class="muted">{{ $a->client->name }} ({{ $a->client->code }}) &middot; {{ $a->code }} &middot;
    Completed {{ $a->completed_at->format('j F Y') }}@if($a->assessor) by {{ $a->assessor->name }}@endif</div>

  <h2>Overall result</h2>
  <table>
    <tr>
      <td style="width: 90px; border: 0"><span class="overall">{{ $a->scores['overall'] }}%</span></td>
      <td style="border: 0">
        <table>
          @foreach ($a->scores['categories'] as $key => $score)
            <tr>
              <td style="width: 110px; border: 0; padding: 3px 0">{{ $names[$key] ?? $key }}</td>
              <td style="border: 0; padding: 9px 0 3px"><div class="track"><div class="fill" style="width: {{ $score }}%"></div></div></td>
              <td style="width: 40px; border: 0; padding: 3px 0; text-align: right">{{ $score }}%</td>
            </tr>
          @endforeach
        </table>
      </td>
    </tr>
  </table>
  @if ($a->summary)<p>{!! nl2br(e($a->summary)) !!}</p>@endif

  <h2>Risk areas</h2>
  @if ($risks->isEmpty())
    <p>No high-priority risks were found.</p>
  @else
    <ul>@foreach ($risks as $r)<li><strong>{{ $r->area }}</strong>: {{ $r->gap }}</li>@endforeach</ul>
  @endif

  <h2>Gaps and proposed action plan</h2>
  @if ($a->improvementPlans->isEmpty())
    <p>No gaps were found.</p>
  @else
  <table>
    <thead><tr><th style="width: 18%">Area</th><th style="width: 32%">Gap</th><th>Recommended action</th><th style="width: 9%">Priority</th><th style="width: 13%">Target</th></tr></thead>
    @foreach ($a->improvementPlans as $p)
      <tr><td>{{ $p->area }}</td><td>{{ $p->gap }}</td><td>{{ $p->action }}</td><td>{{ ucfirst($p->priority) }}</td><td>{{ $p->target_date?->format('j M Y') }}</td></tr>
    @endforeach
  </table>
  @endif

  <h2>Detailed answers</h2>
  <p class="muted">Scored from 1 (not in place) to 5 (fully in place).</p>
  <table>
    <thead><tr><th style="width: 18%">Area</th><th>Question</th><th style="width: 8%">Score</th><th style="width: 32%">Note</th></tr></thead>
    @foreach ($a->responses as $r)
      <tr><td>{{ $r->area }}</td><td>{{ $r->prompt }}</td><td>{{ $r->score }}/5</td><td>{{ $r->note }}</td></tr>
    @endforeach
  </table>
</body>
</html>
