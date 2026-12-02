{{--
    The generated activity memo (App\Services\MemoDocument), in the layout of the
    Board's internal memo template (files/MEMO Template .docx): US Letter, the
    template's margins, black text, bold TO / FROM / DATE / REF NO / SUBJECT, numbered
    section headings, the request for approval, the four signature blocks, then
    Annex: A (Activity Budget Request; the signatures are not repeated there) and the
    Participants table. "Page n of N" is stamped by MemoDocument::pdf().
    The font is Gill Sans MT (App\Support\DocumentFont); the template itself uses Trebuchet MS.
--}}
@use('App\Support\DocumentFont')
@use('App\Support\Money')
@php
    $a = $activity;
    $kes = fn (int $cents) => number_format(intdiv($cents, 100)).($cents % 100 ? '.'.str_pad((string) ($cents % 100), 2, '0', STR_PAD_LEFT) : '');
    $para = fn (?string $text) => nl2br(e(trim((string) $text)));
    $logo = public_path('images/ngcdf-logo.png');
    $upper = fn (?string $text) => mb_strtoupper((string) $text);
    // Rows of the budget table that share an item description are merged in its first column, as in the template.
    $spans = [];
    foreach ($detailed as $i => $r) {
        $first = $i === 0 || $detailed[$i - 1]['item'] !== $r['item'];
        $spans[$i] = $first ? collect(array_slice($detailed, $i))->takeWhile(fn ($x) => $x['item'] === $r['item'])->count() : 0;
    }
    $datesDiffer = collect($itinerary)->contains(fn ($p) => ! $p['from']->equalTo($a->start_date) || ! $p['to']->equalTo($a->end_date));
@endphp
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <title>{{ $a->reference }} · Internal memo · RESTRICTED</title>
    <style>
        {!! DocumentFont::faces() !!}
        /* Even 1in side margins (5 November 2026): the template's 0.43in right margin left the page lopsided. */
        @page { margin: 36pt 72pt 72pt 72pt; }
        body { font-family: {!! DocumentFont::STACK !!}; font-size: 11pt; color: #000; line-height: 1.3; }
        table.brand { width: 100%; border-collapse: collapse; border-bottom: 2pt solid #000; margin-bottom: 8pt; }
        table.brand td { vertical-align: middle; padding: 0 0 6pt; }
        table.brand td.logo { width: 92pt; }
        table.brand img { height: 66pt; }
        table.brand td.org { text-align: center; font-size: 15pt; letter-spacing: .3pt; line-height: 1.6; }
        .kind { text-align: center; font-weight: bold; font-size: 15pt; text-decoration: underline; margin: 6pt 0 10pt; }
        table.head { width: 100%; border-collapse: collapse; border-bottom: 1.5pt solid #000; margin: 0 0 10pt; }
        table.head td { padding: 0 0 9pt; vertical-align: top; font-weight: bold; font-size: 12pt; }
        table.head td.k { width: 78pt; }
        table.head td.v { text-transform: uppercase; text-align: left; }
        h2 { font-size: 12pt; font-weight: bold; margin: 12pt 0 6pt; }
        p { margin: 0 0 8pt; text-align: justify; }
        ul.bullets { margin: 0 0 8pt 18pt; padding: 0; }
        ul.bullets li { margin: 0 0 3pt; text-align: justify; }
        .sign { margin-top: 14pt; page-break-inside: avoid; }
        .sign .label { font-weight: bold; margin-bottom: 8pt; }
        .sign table { width: 100%; border-collapse: collapse; }
        .sign td { padding: 0; vertical-align: bottom; }
        .sign .des { font-weight: bold; margin-top: 1pt; }
        .annex { page-break-before: always; }
        .annex .title { font-weight: bold; }
        .annex .heading { font-weight: bold; text-decoration: underline; margin-bottom: 4pt; }
        table.grid { width: 100%; border-collapse: collapse; margin: 2pt 0 12pt; font-size: 9pt; table-layout: fixed; }
        table.grid th, table.grid td { border: 1pt solid #000; padding: 2pt 3pt; vertical-align: top; word-wrap: break-word; overflow-wrap: break-word; }
        table.grid th { text-align: left; font-weight: bold; font-size: 8pt; }
        table.grid thead { display: table-header-group; }
        table.grid tr { page-break-inside: avoid; }
        table.grid .num { text-align: right; }
        table.grid .mid { text-align: center; }
        table.grid tr.total td { font-weight: bold; }
        table.people { width: 70%; table-layout: auto; }
        table.duration { width: 100%; } /* the same width as the budget table below it */
        .note { font-size: 9.5pt; }
    </style>
</head>
<body>
    {{-- ── The memo ─────────────────────────────────────────────── --}}
    <table class="brand">
        <tr>
            <td class="logo">@if (is_file($logo))<img src="{{ $logo }}" alt="NG-CDF Board">@endif</td>
            <td class="org">NATIONAL GOVERNMENT CONSTITUENCIES<br>DEVELOPMENT FUND BOARD</td>
        </tr>
    </table>
    <div class="kind">INTERNAL MEMO</div>

    <table class="head">
        <tr><td class="k">TO:</td><td class="v">{{ $to }}</td></tr>
        <tr><td class="k">FROM:</td><td class="v">{{ $from }}</td></tr>
        <tr><td class="k">DATE:</td><td class="v">{{ $upper($date->format('jS F, Y')) }}</td></tr>
        <tr><td class="k">REF NO:</td><td class="v">{{ $refNo }}</td></tr>
        <tr><td class="k">SUBJECT:</td><td class="v">{{ $a->title }}</td></tr>
    </table>

    @foreach ($sections as $section)
        <h2>{{ $section['number'] }}&nbsp;&nbsp;&nbsp;{{ $section['heading'] }}</h2>
        @foreach ($section['paragraphs'] as $text)
            @if (trim($text) === '')
                <p><em>Not provided.</em></p>
            @else
                <p>{!! $para($text) !!}</p>
            @endif
        @endforeach
        @if ($section['bullets'] !== [])
            <ul class="bullets">@foreach ($section['bullets'] as $item)<li>{{ $item }}</li>@endforeach</ul>
        @endif
    @endforeach

    <h2>{{ count($sections) + 1 }}.0&nbsp;&nbsp;&nbsp;Request for approval</h2>
    @forelse ($requestTyped as $text)
        <p>{!! $para($text) !!}</p>
    @empty
        <p>{!! $request !!}</p>
        <p>Therefore, this is to seek your authority for the above activity and the accompanying budget, to enable achievement of the intended activity.</p>
    @endforelse

    @include('memos.partials.signatures', ['signatures' => $signatures])

    {{-- ── Annex: A, Activity Budget Request ────────────────────── --}}
    <div class="annex">
        <div class="title">Annex: A</div>
        <div class="heading">Activity Budget Request</div>
        <p>The following officers will be attending the activity, from {{ $a->start_date->format('jS F Y') }} (planned start) to {{ $a->end_date->format('jS F Y') }} (expected completion), at {{ $a->locationSummary() ?: 'the venue stated' }}:</p>
        <table class="grid duration">
            <tr><th>PLANNED START</th><th>EXPECTED COMPLETION</th><th class="mid">TOTAL DAYS</th><th class="mid">TOTAL NIGHTS</th></tr>
            <tr><td>{{ $a->start_date->format('d M Y') }}</td><td>{{ $a->end_date->format('d M Y') }}</td><td class="mid">{{ $period->days }}</td><td class="mid">{{ $period->nights() }}@if ($period->departure()) (from {{ $period->departure()->format('d M Y') }})@endif</td></tr>
        </table>

        <div class="title">BUDGET</div>
        <table class="grid">
            <colgroup><col style="width: 118pt"><col style="width: 104pt"><col style="width: 32pt"><col style="width: 28pt"><col style="width: 44pt"><col style="width: 58pt"><col style="width: 84pt"></colgroup>
            <thead>
                <tr><th>ITEM DESCRIPTION</th><th>CATEGORIES</th><th class="mid">SCALE</th><th class="mid">PAX</th><th class="mid">{{ $nightsBasis ? 'NIGHTS' : 'DAYS' }}</th><th class="num">RATE</th><th class="num">AMOUNT (KSHS)</th></tr>
            </thead>
            <tbody>
                @forelse ($detailed as $i => $r)
                    <tr>
                        @if ($spans[$i] > 0)<td rowspan="{{ $spans[$i] }}">{{ $upper($r['item']) }}</td>@endif
                        <td>{{ $r['category'] }}</td>
                        <td class="mid">{{ $r['scale'] }}</td>
                        <td class="mid">{{ $r['pax'] ?? '' }}</td>
                        <td class="mid">{{ $r['days'] ?? '' }}</td>
                        <td class="num">{{ $r['rate'] !== null ? $kes($r['rate']) : '' }}</td>
                        <td class="num">{{ $kes($r['amount']) }}</td>
                    </tr>
                @empty
                    <tr><td colspan="7">No cost lines have been entered.</td></tr>
                @endforelse
                <tr class="total"><td colspan="6">Total</td><td class="num">{{ $kes($total) }}</td></tr>
            </tbody>
        </table>
        @if ($adjusted)<p class="note">"(adjusted)" marks an amount the Office of the CEO changed with a recorded reason.</p>@endif
    </div>

    {{-- ── Participants ──────────────────────────────────────────── --}}
    <div class="annex">
        <div class="title" style="margin-bottom: 8pt;">Participants</div>
        <table class="grid {{ $datesDiffer ? '' : 'people' }}">
            <thead><tr><th class="num">No.</th><th>Name</th><th>Designation</th>@if ($datesDiffer)<th>Dates</th>@endif</tr></thead>
            <tbody>
                @forelse ($itinerary as $i => $r)
                    <tr>
                        <td class="num">{{ $i + 1 }}.</td>
                        <td>{{ $r['name'] }}@if ($r['note'])<br><span class="note">{{ $r['note'] }}</span>@endif</td>
                        <td>{{ $r['designation'] }}</td>
                        @if ($datesDiffer)<td class="mid">{{ $r['from']->format('d M') }} to {{ $r['to']->format('d M Y') }}</td>@endif
                    </tr>
                @empty
                    <tr><td colspan="{{ $datesDiffer ? 4 : 3 }}">No participants have been added.</td></tr>
                @endforelse
            </tbody>
        </table>

        @if ($externalPayments !== [])
            <div class="title" style="margin: 4pt 0 8pt;">External participants: payments</div>
            <table class="grid">
                <colgroup><col style="width: 22pt"><col style="width: 66pt"><col style="width: 62pt"><col style="width: 58pt"><col style="width: 40pt"><col style="width: 100pt"><col style="width: 44pt"><col style="width: 76pt"></colgroup>
                <thead><tr><th class="num">No.</th><th>Name</th><th>Designation</th><th>Dates</th><th class="mid">DAYS / NIGHTS</th><th>RATE</th><th class="mid">PAID FOR</th><th class="num">AMOUNT (KSHS)</th></tr></thead>
                <tbody>
                    @foreach ($externalPayments as $i => $r)
                        <tr>
                            <td class="num">{{ $i + 1 }}.</td>
                            <td>{{ $r['name'] }}</td>
                            <td>{{ $r['designation'] }}</td>
                            <td class="mid">{{ $r['from']->format('d M') }} to {{ $r['to']->format('d M Y') }}</td>
                            <td class="mid">{{ $r['days'] }} / {{ $r['nights'] }}</td>
                            <td>{{ $r['rate'] }}</td>
                            <td class="mid">{{ $r['units'] }}</td>
                            <td class="num">{{ $kes($r['amount']) }}</td>
                        </tr>
                    @endforeach
                    <tr class="total"><td colspan="7">Total, included in the budget above</td><td class="num">{{ $kes(collect($externalPayments)->sum('amount')) }}</td></tr>
                </tbody>
            </table>
        @endif
    </div>
</body>
</html>
