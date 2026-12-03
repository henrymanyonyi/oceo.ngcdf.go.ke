{{--
    An international rate (App\Livewire\Concerns\EntersInternationalRates, App\Services\ActivityEditor::internationalRateAttributes):
    the rate agreed in a foreign currency, how often it is paid (per night, per day or once for the whole activity) and what
    that same rate converts to in Kenya shillings. The exchange it implies is shown as the two are typed; only the
    shillings figure is ever totalled. Bind to intlCurrency, intlForeign, intlLocal, intlUnit.
--}}
@props(['unitModel' => 'intlUnit', 'id' => 'intl'])
@use('App\Support\Ui')
@use('App\Support\Currency')
@use('App\Enums\RateUnit')
@php $sel = Ui::CONTROL.' appearance-none pr-8'; @endphp
<div class="space-y-3" x-data="{
        currency: $wire.entangle('intlCurrency'),
        foreign: $wire.entangle('intlForeign'),
        local: $wire.entangle('intlLocal'),
        unit: $wire.entangle('{{ $unitModel }}'),
        num(v) { return parseFloat(String(v || '').replace(/,/g, '')) || 0; },
        get exchange() { const f = this.num(this.foreign), l = this.num(this.local); return f > 0 && l > 0 ? (l / f).toLocaleString('en-KE', { minimumFractionDigits: 2, maximumFractionDigits: 4 }) : null; },
        get unitWords() { return this.unit === 'day' ? 'per day' : (this.unit === 'once' ? 'for the whole activity' : 'per night'); },
    }">
    <div class="grid grid-cols-1 sm:grid-cols-2 gap-3">
        <x-ui.field label="Currency" for="{{ $id }}-c" error="intlCurrency" required>
            <select id="{{ $id }}-c" x-model="currency" class="{{ $sel }}">@foreach (Currency::NAMES as $code => $name)<option value="{{ $code }}">{{ $name }} ({{ $code }})</option>@endforeach</select>
        </x-ui.field>
        <x-ui.field label="Paid" for="{{ $id }}-u" error="{{ $unitModel }}" required>
            <select id="{{ $id }}-u" x-model="unit" class="{{ $sel }}">@foreach (RateUnit::cases() as $u)<option value="{{ $u->value }}">{{ $u->label() }}</option>@endforeach</select>
        </x-ui.field>
        <x-ui.field label="Rate in the foreign currency" for="{{ $id }}-f" error="intlForeign" required :hint="'Per person, paid '.'as chosen above.'">
            <input id="{{ $id }}-f" type="text" inputmode="decimal" x-model="foreign" class="{{ Ui::CONTROL }} font-numeric" placeholder="e.g. 200.00">
        </x-ui.field>
        <x-ui.field label="The same rate in Kenya shillings (KES)" for="{{ $id }}-l" error="intlLocal" required hint="What the rate comes to when converted. This is the amount added to the costs.">
            <input id="{{ $id }}-l" type="text" inputmode="decimal" x-model="local" class="{{ Ui::CONTROL }} font-numeric" placeholder="e.g. 25,900.00">
        </x-ui.field>
    </div>
    <p class="rounded-lg border border-slate-200 bg-slate-50 px-3 py-2 text-[12px] text-slate-600" aria-live="polite">
        <template x-if="exchange"><span><span x-text="currency + ' ' + foreign + ' ' + unitWords"></span> = <strong>KES <span x-text="local"></span></strong> <span x-text="unitWords"></span>, a rate of KES <span x-text="exchange"></span> to the <span x-text="currency"></span>.</span></template>
        <template x-if="! exchange"><span>Give both amounts to see the rate you are using. The system multiplies the shillings figure by the nights, days or people.</span></template>
    </p>
</div>
