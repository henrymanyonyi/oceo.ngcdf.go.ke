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
    // A short date range: "3 to 4 Dec 2026", "28 Nov to 2 Dec 2026", or one day "3 Dec 2026".
    $range = function ($from, $to) {
        if ($from->isSameDay($to)) {
            return $from->format('j M Y');
        }
        if ($from->isSameMonth($to)) {
            return $from->format('j').' to '.$to->format('j M Y');
        }

        return $from->format('j M').' to '.$to->format('j M Y');
    };
    // Every budget row carries its own item description: merged (rowspan) cells break across pages in the PDF and shift the columns.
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
        /* The external participants' payments sit on their own page. */
        .wide { page-break-inside: avoid; }
        .wide .title { font-weight: bold; }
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
        /* Formatted text from the editor (App\Support\RichText): the same look as the plain paragraphs and bullets. */
        .rt p { margin: 0 0 6pt; text-align: justify; }
        .rt h3, .rt h4 { font-size: 11pt; font-weight: bold; margin: 8pt 0 4pt; }
        .rt ul, .rt ol { margin: 0 0 6pt 18pt; padding: 0; }
        .rt li { margin: 0 0 3pt; text-align: justify; }
        .rt blockquote { margin: 0 0 6pt 18pt; }
        .rt table { width: 100%; border-collapse: collapse; margin: 2pt 0 8pt; font-size: 10pt; }
        .rt th, .rt td { border: 1pt solid #000; padding: 2pt 4pt; vertical-align: top; text-align: left; }
        .rt th { font-weight: bold; background: #eee; }
        .rt tr { page-break-inside: avoid; }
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
        table.grid { width: 100%; border-collapse: collapse; margin: 2pt 0 12pt; font-size: 9pt; }
        table.grid th, table.grid td { border: 1pt solid #000; padding: 2pt 3pt; vertical-align: top; word-wrap: break-word; overflow-wrap: break-word; }
        table.grid th { text-align: left; font-weight: bold; font-size: 8pt; }
        table.grid thead { display: table-header-group; }
        table.grid tr { page-break-inside: avoid; }
        table.grid .num { text-align: right; }
        table.grid .mid { text-align: center; }
        table.grid tr.total td { font-weight: bold; }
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
        @if ($section['html'])
            <div class="rt">{!! $section['html'] !!}</div>
        @endif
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
    @if ($requestHtml)
        <div class="rt">{!! $requestHtml !!}</div>
    @endif
    @forelse ($requestTyped as $text)
        <p>{!! $para($text) !!}</p>
    @empty
        @if (! $requestHtml)
        <p>{!! $request !!}</p>
        <p>Therefore, this is to seek your authority for the above activity and the accompanying budget, to enable achievement of the intended activity.</p>
        @endif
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
            <thead>
                <tr><th style="width: 140pt">ITEM DESCRIPTION</th><th style="width: 92pt">CATEGORIES</th><th class="mid" style="width: 30pt">SCALE</th><th class="mid" style="width: 28pt">PAX</th><th class="mid" style="width: 42pt">{{ $nightsBasis ? 'NIGHTS' : 'DAYS' }}</th><th class="num" style="width: 52pt">RATE</th><th class="num" style="width: 84pt">AMOUNT (KSHS)</th></tr>
            </thead>
            <tbody>
                @forelse ($detailed as $i => $r)
                    <tr>
                        <td>{{ $upper($r['item']) }}</td>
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

        @if ($internationalRates !== [])
    <div class="wide">
            <div class="title" style="margin: 4pt 0 8pt;">International rates</div>
            <table class="grid">
                <thead><tr><th class="num" style="width: 24pt">No.</th><th style="width: 90pt">Name</th><th style="width: 80pt">RATE AGREED</th><th style="width: 56pt">KSHS PER UNIT</th><th style="width: 70pt">Paid</th><th class="num" style="width: 74pt">AMOUNT (KSHS)</th></tr></thead>
                <tbody>
                    @foreach ($internationalRates as $i => $r)
                        <tr>
                            <td class="num">{{ $i + 1 }}.</td>
                            <td>{{ $r['name'] }}<br><span class="note">{{ $r['who'] }}{{ $r['people'] > 1 ? ', '.$r['people'].' people' : '' }}</span></td>
                            <td>{{ $r['currency'] }} {{ $kes($r['foreign']) }} {{ $r['per'] }}<br><span class="note">at KES {{ $r['exchange'] }} to the {{ $r['currency'] }}</span></td>
                            <td class="num">{{ $kes($r['local']) }}</td>
                            <td>{{ $r['units'] }}{{ $r['people'] > 1 ? ' × '.$r['people'].' people' : '' }}</td>
                            <td class="num">{{ $kes($r['amount']) }}</td>
                        </tr>
                    @endforeach
                    <tr class="total"><td colspan="5">Total</td><td class="num">{{ $kes(collect($internationalRates)->sum('amount')) }}</td></tr>
                </tbody>
            </table>
            <p class="note">The shillings figure is the rate agreed in the foreign currency converted at the exchange shown; the budget uses the shillings figure only.</p>
    </div>
    @endif

        @if ($externalPayments !== [])
    <div class="wide">
            <div class="title" style="margin: 4pt 0 8pt;">External participants: payments</div>
            <table class="grid">
                <thead><tr><th class="num" style="width: 24pt">No.</th><th style="width: 76pt">Name</th><th style="width: 64pt">Designation</th><th style="width: 140pt">Dates, days and nights</th><th style="width: 90pt">RATE (KSHS)</th><th class="num" style="width: 74pt">AMOUNT (KSHS)</th></tr></thead>
                <tbody>
                    @foreach ($externalPayments as $i => $r)
                        <tr>
                            <td class="num">{{ $i + 1 }}.</td>
                            <td>{{ $r['name'] }}</td>
                            <td>{{ $r['designation'] }}</td>
                            <td>{{ $range($r['from'], $r['to']) }}<br><span class="note">{{ $r['days'] }} {{ $r['days'] === 1 ? 'day' : 'days' }}, {{ $r['nights'] }} {{ $r['nights'] === 1 ? 'night' : 'nights' }}; paid {{ $r['units'] }}</span></td>
                            <td>{{ $r['rate'] }}</td>
                            <td class="num">{{ $kes($r['amount']) }}</td>
                        </tr>
                    @endforeach
                    <tr class="total"><td colspan="5">Total</td><td class="num">{{ $kes(collect($externalPayments)->sum('amount')) }}</td></tr>
                </tbody>
            </table>
    </div>
    @endif
    </div>

    {{-- ── Participants ──────────────────────────────────────────── --}}
    <div class="annex">
        <div class="title" style="margin-bottom: 8pt;">Participants</div>
        <table class="grid">
            <thead><tr><th class="num" style="width: 28pt">No.</th><th style="width: {{ $datesDiffer ? 150 : 200 }}pt">Name</th><th>Designation</th>@if ($datesDiffer)<th style="width: 100pt">Dates</th>@endif</tr></thead>
            <tbody>
                @forelse ($itinerary as $i => $r)
                    <tr>
                        <td class="num">{{ $i + 1 }}.</td>
                        <td>{{ $r['name'] }}@if ($r['note'])<br><span class="note">{{ $r['note'] }}</span>@endif</td>
                        <td>{{ $r['designation'] }}</td>
                        @if ($datesDiffer)<td class="mid">{{ $range($r['from'], $r['to']) }}</td>@endif
                    </tr>
                @empty
                    <tr><td colspan="{{ $datesDiffer ? 4 : 3 }}">No participants have been added.</td></tr>
                @endforelse
            </tbody>
        </table>
    </div>
</body>
</html>
