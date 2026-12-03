{{--
    "Rate to be charged" when officers or a group are added, or their rate changed (App\Livewire\Concerns\EntersInternationalRates):
    Local, the DSA scale as always (the slot says which), or International, a rate agreed in a foreign currency with its
    shillings equivalent. Bound to rateScope; the international fields are components/memo/international-fields.
--}}
@props(['scope', 'id' => 'rs', 'local' => 'Each officer is paid the DSA rate of their job grade.'])
@use('App\Support\Ui')
<fieldset class="rounded-lg border border-slate-200 p-3 space-y-3">
    <legend class="{{ Ui::MICRO }} px-1">Rate to be charged</legend>
    <div class="grid grid-cols-1 sm:grid-cols-2 gap-2">
        @foreach (['local' => ['Local rate', $local], 'international' => ['International rate', 'Agreed in a foreign currency (e.g. US dollars), with what it converts to in shillings']] as $value => [$title, $line])
            <label class="flex items-start gap-2 rounded-lg border px-3 py-2 cursor-pointer {{ $scope === $value ? 'border-emerald-300 bg-emerald-50/60' : 'border-slate-200 hover:bg-slate-50' }}">
                <input type="radio" value="{{ $value }}" wire:model.live="rateScope" class="mt-0.5 border-slate-300 text-emerald-600 focus:ring-emerald-500">
                <span><span class="block text-[13px] font-semibold text-slate-700">{{ $title }}</span><span class="block text-[11px] text-slate-500">{{ $line }}</span></span>
            </label>
        @endforeach
    </div>
    @if ($scope === 'international')
        <x-memo.international-fields :id="$id" />
        <p class="text-[11px] text-slate-500">The payment is worked out for you (the shillings rate × nights, days or people) and added to the planned costs as one line per person or group. It is paid whatever the venue.</p>
    @else
        {{ $slot }}
    @endif
</fieldset>
