{{--
    The full budget computation of an activity, as the memo's Annex A prints it (App\Services\MemoDocument::data):
    every cost line, officers, groups added by number, external participants and shared costs, with pax × days × rate
    and the total, then the total by who it is for. One source with the PDF, so the two never disagree.
--}}
@props(['activity'])
@use('App\Support\Money')
@php
    $doc = app(\App\Services\MemoDocument::class)->data($activity);
    $rows = $doc['detailed'];
    $total = $doc['total'];
    $nightsBasis = $doc['nightsBasis'];
    $kes = fn (?int $cents) => $cents === null ? '' : Money::format($cents);
@endphp

<div {{ $attributes->merge(['class' => 'mt-4 pt-4 border-t border-slate-100']) }}>
    <p class="text-[12px] font-semibold text-slate-700 mb-2">Budget computation</p>
    @if ($rows === [])
        <p class="text-[12px] text-slate-400">No cost lines have been entered yet.</p>
    @else
        <div class="overflow-x-auto rounded-lg border border-slate-200">
            <table class="min-w-full text-[12px]">
                <thead class="bg-slate-50 text-slate-500">
                    <tr>
                        <th class="px-2.5 py-1.5 text-left font-semibold">Item</th>
                        <th class="px-2.5 py-1.5 text-left font-semibold">For</th>
                        <th class="px-2.5 py-1.5 text-center font-semibold">Scale</th>
                        <th class="px-2.5 py-1.5 text-center font-semibold">Pax</th>
                        <th class="px-2.5 py-1.5 text-center font-semibold">{{ $nightsBasis ? 'Nights' : 'Days' }}</th>
                        <th class="px-2.5 py-1.5 text-right font-semibold">Rate</th>
                        <th class="px-2.5 py-1.5 text-right font-semibold">Amount (KES)</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-slate-100">
                    @foreach ($rows as $r)
                        <tr>
                            <td class="px-2.5 py-1.5 text-slate-700">{{ $r['item'] }}</td>
                            <td class="px-2.5 py-1.5 text-slate-600">{{ $r['category'] }}</td>
                            <td class="px-2.5 py-1.5 text-center text-slate-600">{{ $r['scale'] }}</td>
                            <td class="px-2.5 py-1.5 text-center font-numeric">{{ $r['pax'] ?? '' }}</td>
                            <td class="px-2.5 py-1.5 text-center font-numeric whitespace-nowrap">{{ $r['days'] ?? '' }}</td>
                            <td class="px-2.5 py-1.5 text-right font-numeric whitespace-nowrap">{{ $kes($r['rate']) }}</td>
                            <td class="px-2.5 py-1.5 text-right font-numeric font-semibold whitespace-nowrap">{{ $kes($r['amount']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
                <tfoot class="bg-emerald-50">
                    <tr>
                        <td colspan="6" class="px-2.5 py-2 font-bold text-slate-800">Total budget</td>
                        <td class="px-2.5 py-2 text-right font-bold font-numeric whitespace-nowrap">{{ $kes($total) }}</td>
                    </tr>
                </tfoot>
            </table>
        </div>

        @if (count($doc['byDepartment']) > 0)
            <p class="text-[11px] font-semibold text-slate-500 mt-3 mb-1">Total by who it is for</p>
            <ul class="text-[12px] divide-y divide-slate-100 rounded-lg border border-slate-200">
                @foreach ($doc['byDepartment'] as $d)
                    <li class="flex items-center justify-between gap-3 px-2.5 py-1.5">
                        <span class="text-slate-700">{{ $d['label'] }}@if ($d['people'] !== null)<span class="text-slate-400"> · {{ $d['people'] }} {{ Str::plural('person', $d['people']) }}</span>@endif</span>
                        <span class="font-numeric whitespace-nowrap">{{ $kes($d['amount']) }}</span>
                    </li>
                @endforeach
                <li class="flex items-center justify-between gap-3 px-2.5 py-1.5 bg-emerald-50 font-bold"><span>Total</span><span class="font-numeric">{{ $kes($total) }}</span></li>
            </ul>
        @endif
    @endif
</div>
