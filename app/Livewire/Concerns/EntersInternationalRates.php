<?php

namespace App\Livewire\Concerns;

use App\Enums\RateUnit;
use App\Support\Currency;
use App\Support\Money;

/**
 * An international rate (4 December 2026), typed where participants are added or their rate changed: the Head of
 * Department's team page, the Office of the CEO's activity page and the officer's memo page. The user says whether
 * the applicable rate is local (as always: the DSA scale) or international, and for international gives the rate
 * agreed in a foreign currency, whether it is paid per night, per day or once for the whole activity, and what that
 * same rate converts to in Kenya shillings. The system works out the rest (App\Services\DsaCalculator); the rules
 * live in App\Services\ActivityEditor::internationalRateAttributes. Fields: components/memo/international-rate.
 */
trait EntersInternationalRates
{
    /** 'local' (DSA scale) or 'international'. */
    public string $rateScope = 'local';

    public string $intlCurrency = Currency::DEFAULT;

    /** The rate in the foreign currency. */
    public string $intlForeign = '';

    /** The same rate in Kenya shillings. */
    public string $intlLocal = '';

    public string $intlUnit = 'night';

    protected const INTL_FIELDS = ['rateScope', 'intlCurrency', 'intlForeign', 'intlLocal', 'intlUnit'];

    protected const INTL_ATTRIBUTES = ['intlCurrency' => 'currency', 'intlForeign' => 'rate in the foreign currency', 'intlLocal' => 'rate in Kenya shillings', 'intlUnit' => 'paid'];

    /** Rules for the international fields; $active says whether they apply (the scope or the external rate source chosen). */
    protected function internationalRules(bool $active, bool $withUnit = true): array
    {
        if (! $active) {
            return [];
        }
        $amount = ['required', 'regex:/^\d{1,3}(,?\d{3})*(\.\d{1,2})?$/', 'not_regex:/^[0,.]+$/'];

        return [
            'intlCurrency' => ['required', 'in:'.implode(',', array_keys(Currency::NAMES))],
            'intlForeign' => $amount,
            'intlLocal' => $amount,
            ...($withUnit ? ['intlUnit' => ['required', 'in:'.implode(',', array_column(RateUnit::cases(), 'value'))]] : []),
        ];
    }

    /** @return array<string, string> */
    protected function internationalMessages(): array
    {
        return [
            'intlForeign.regex' => 'Enter an amount such as 200.00.',
            'intlForeign.not_regex' => 'Enter the rate, more than 0.',
            'intlLocal.regex' => 'Enter an amount such as 25,900.00.',
            'intlLocal.not_regex' => 'Enter what it converts to in Kenya shillings, more than KES 0.',
        ];
    }

    /** @return array{currency: string, foreign: string, local: string, unit: string} as ActivityEditor::internationalRateAttributes() takes it */
    protected function internationalInput(?string $unit = null): array
    {
        return ['currency' => $this->intlCurrency, 'foreign' => $this->intlForeign, 'local' => $this->intlLocal, 'unit' => $unit ?? $this->intlUnit];
    }

    /** The international rate when chosen for officers and groups, else null (the local rate). */
    protected function internationalOrNull(): ?array
    {
        return $this->rateScope === 'international' ? $this->internationalInput() : null;
    }

    protected function resetInternational(): void
    {
        $this->reset(self::INTL_FIELDS);
    }

    /** The shillings one unit of the currency was taken at, for showing beside the fields; '' until both amounts are typed. */
    public function intlExchange(): string
    {
        try {
            $foreign = Money::toCents(str_replace(',', '', $this->intlForeign) ?: null);
            $local = Money::toCents(str_replace(',', '', $this->intlLocal) ?: null);
        } catch (\Throwable) {
            return '';
        }

        return $foreign > 0 && $local > 0 ? Currency::displayRate(Currency::exchangeRate($foreign, $local)) : '';
    }
}
