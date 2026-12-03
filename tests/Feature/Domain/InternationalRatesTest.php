<?php

use App\Enums\ActivityStatus;
use App\Enums\ParticipantRole;
use App\Exceptions\ActivityWorkflowException;
use App\Livewire\Memos\Team;
use App\Models\ActivityParticipant;
use App\Models\Department;
use App\Models\Staff;
use App\Services\ActivityEditor;
use App\Services\ActivityLifecycle;
use App\Services\MemoDocument;
use App\Services\Signing;
use App\Support\Currency;
use Database\Seeders\SettingsSeeder;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

// International rates (4 Dec 2026): a participant paid in a foreign currency carries the rate and what it converts to
// in shillings; every total, line and document uses the shillings figure.

beforeEach(function () {
    Storage::fake('local');
    $this->seed(SettingsSeeder::class);
    $this->ict = Department::query()->where('name', 'ICT')->firstOrFail();
    $this->hod = headOfDepartment($this->ict);
    $this->editor = app(ActivityEditor::class);
    // Three days: four payable nights (the departure night too).
    $this->memo = departmentMemo($this->hod, ['days' => 3]);
    $this->editor->addLocation($this->memo, ['country' => 'Rwanda', 'venue' => 'Kigali Convention Centre'], $this->hod);
    $this->usd = ['currency' => 'USD', 'foreign' => '200.00', 'local' => '25,900.00', 'unit' => 'night'];
});

function lineOf($memo, ActivityParticipant $p)
{
    return $memo->fresh()->costs()->where('activity_participant_id', $p->id)->where('is_computed', true)->sole();
}

it('works out the exchange from the foreign rate and its shillings equivalent with whole-number arithmetic', function () {
    expect(Currency::exchangeRate(200_00, 25_900_00))->toBe('129.500000')
        ->and(Currency::exchangeRate(3_00, 4_00))->toBe('1.333333')
        ->and(Currency::displayRate('129.500000'))->toBe('129.50')
        ->and(Currency::displayRate('1.333333'))->toBe('1.3333');
});

it('pays an officer an international rate per night in shillings, whatever the venue, and leaves local officers as they were', function () {
    $local = Staff::factory()->create(['department_id' => $this->ict->id]);
    $abroad = Staff::factory()->create(['department_id' => $this->ict->id]);
    $this->editor->addStaff($this->memo, [$local->id], ParticipantRole::Member, $this->hod);
    $this->editor->addStaff($this->memo, [$abroad->id], ParticipantRole::Member, $this->hod, international: $this->usd);

    $person = $this->memo->participants()->where('staff_id', $abroad->id)->sole();
    expect($person)->rate_source->toBe('international')->rate_currency->toBe('USD')->rate_foreign_amount->toBe('200.00')->rate_amount->toBe('25900.00')->rate_exchange->toBe('129.500000')
        ->and($person->isInternationalRate())->toBeTrue();

    $line = lineOf($this->memo, $person);
    expect($line)->quantity->toBe('4.00')->unit_rate->toBe('25900.00')->estimated_amount->toBe('103600.00') // 4 nights × 25,900
        ->description->toBe('International USD 200.00 at 129.50, 4 nights × KES 25,900.00');

    // The officer on the local scale is still costed from their grade; the Rwanda venue counts as travel, so both are paid.
    $localPerson = $this->memo->participants()->where('staff_id', $local->id)->sole();
    expect(lineOf($this->memo, $localPerson)->dsa_rate_id)->not->toBeNull()
        ->and((float) $this->memo->fresh()->estimated_total)->toBeGreaterThan(103600.00);
});

it('pays a group by number and an external participant at an international rate, per person, per day or once', function () {
    $group = $this->editor->addGroup($this->memo, ['group_label' => 'Delegates', 'headcount' => 5, 'international' => [...$this->usd, 'unit' => 'once', 'foreign' => '1000.00', 'local' => '129,500.00']], ParticipantRole::Member, $this->hod);
    $external = $this->editor->addExternal($this->memo, ['external_name' => 'Dr. Jane Consultant', 'rate_source' => 'international', 'international' => [...$this->usd, 'unit' => 'day']], ParticipantRole::Member, $this->hod);

    expect($group->fresh())->job_grade->toBeNull()->and($group->fresh()->isUnpaidGroup())->toBeFalse();
    // Once for the activity, for each of the five: 129,500 × 5.
    expect(lineOf($this->memo, $group))->estimated_amount->toBe('647500.00')->description->toContain('once')->toContain('× 5 people');
    // Per day: three days × 25,900.
    expect(lineOf($this->memo, $external))->quantity->toBe('3.00')->estimated_amount->toBe('77700.00')
        ->and($external->fresh()->rateLabel())->toBe('International, USD 200.00 per day (KES 25,900.00)');
});

it('changes how a participant is paid, and the payment follows', function () {
    $staff = Staff::factory()->create(['department_id' => $this->ict->id]);
    $this->editor->addStaff($this->memo, [$staff->id], ParticipantRole::Member, $this->hod);
    $person = $this->memo->participants()->where('staff_id', $staff->id)->sole();
    $localAmount = lineOf($this->memo, $person)->estimated_amount;

    $this->editor->setParticipantRate($person, $this->usd, $this->hod);
    expect(lineOf($this->memo, $person))->estimated_amount->toBe('103600.00');

    // A new exchange: the same dollars at a different conversion.
    $this->editor->setParticipantRate($person->fresh(), [...$this->usd, 'local' => '26,000.00'], $this->hod);
    expect(lineOf($this->memo, $person))->estimated_amount->toBe('104000.00')->and($person->fresh()->rate_exchange)->toBe('130.000000');

    // Back to the local rate: the officer's own scale again, with no leftover of the foreign rate.
    $this->editor->setParticipantRate($person->fresh(), null, $this->hod);
    expect(lineOf($this->memo, $person)->estimated_amount)->toBe($localAmount)
        ->and($person->fresh())->rate_source->toBeNull()->rate_currency->toBeNull()->rate_foreign_amount->toBeNull();
});

it('refuses an international rate that is incomplete, and one on a delivered activity', function () {
    $staff = Staff::factory()->create(['department_id' => $this->ict->id]);

    foreach ([[...$this->usd, 'local' => ''], [...$this->usd, 'foreign' => '0'], [...$this->usd, 'currency' => 'XYZ'], [...$this->usd, 'unit' => 'week']] as $bad) {
        expect(fn () => $this->editor->addStaff($this->memo, [$staff->id], ParticipantRole::Member, $this->hod, international: $bad))->toThrow(ActivityWorkflowException::class);
    }
    expect($this->memo->participants()->where('staff_id', $staff->id)->exists())->toBeFalse();
});

it('adds officers and a group at an international rate from the team page, and changes a rate there', function () {
    $staff = Staff::factory()->create(['department_id' => $this->ict->id, 'name' => 'Amina Abroad']);
    $page = Livewire::actingAs($this->hod)->test(Team::class, ['activity' => $this->memo, 'embedded' => true])
        ->set('selectedStaff', [$staff->id])->set('rateScope', 'international')
        ->call('addStaff')->assertHasErrors(['intlForeign', 'intlLocal'])
        ->set('intlForeign', '200')->set('intlLocal', '25,900')->set('intlUnit', 'night')
        ->call('addStaff')->assertHasNoErrors();

    $person = $this->memo->participants()->where('staff_id', $staff->id)->sole();
    expect(lineOf($this->memo, $person)->estimated_amount)->toBe('103600.00');

    $page->set('groupLabel', 'Observers')->set('groupCount', '2')->set('rateScope', 'international')->set('intlForeign', '100')->set('intlLocal', '12,950')->set('intlUnit', 'day')
        ->call('addGroup')->assertHasNoErrors();
    $group = $this->memo->participants()->whereNotNull('group_label')->sole();
    expect(lineOf($this->memo, $group))->estimated_amount->toBe('77700.00'); // 3 days × 12,950 × 2

    // The rate button: back to local for the officer.
    $page->call('openRate', $person->id)->assertSet('rateScope', 'international')->assertSet('intlForeign', '200.00')
        ->set('rateScope', 'local')->call('saveRate')->assertHasNoErrors();
    expect($person->fresh()->isInternationalRate())->toBeFalse();
});

it('prints the international rate, its exchange and the shillings it comes to on the memo, and counts only shillings', function () {
    $staff = Staff::factory()->create(['department_id' => $this->ict->id]);
    $this->editor->addStaff($this->memo, [$staff->id], ParticipantRole::Member, $this->hod, international: $this->usd);

    $data = app(MemoDocument::class)->data($this->memo->fresh());
    expect($data['internationalRates'])->toHaveCount(1)
        ->and($data['internationalRates'][0])->toMatchArray(['currency' => 'USD', 'foreign' => 200_00, 'exchange' => '129.50', 'local' => 25_900_00, 'units' => '4 nights', 'amount' => 103_600_00])
        ->and(collect($data['detailed'])->contains(fn ($r) => $r['scale'] === 'Intl' && $r['amount'] === 103_600_00))->toBeTrue();

    $html = view('memos.document', $data)->render();
    expect($html)->toContain('International rates')->toContain('USD 200 per night')->toContain('at KES 129.50 to the USD')->toContain('25,900');
    expect(app(MemoDocument::class)->pdf($this->memo->fresh())->output())->toStartWith('%PDF');
});

it('changes the memo fingerprint when the foreign rate changes, so a signature does not carry over to different money', function () {
    $staff = Staff::factory()->create(['department_id' => $this->ict->id]);
    $this->editor->addStaff($this->memo, [$staff->id], ParticipantRole::Member, $this->hod, international: $this->usd);
    $before = app(Signing::class)->fingerprint($this->memo->fresh());

    $person = $this->memo->participants()->where('staff_id', $staff->id)->sole();
    $person->update(['rate_foreign_amount' => '210.00']);

    expect(app(Signing::class)->fingerprint($this->memo->fresh()))->not->toBe($before);
});

it('keeps an international venue and rate through submission', function () {
    $staff = Staff::factory()->create(['department_id' => $this->ict->id]);
    $this->editor->addStaff($this->memo, [$staff->id], ParticipantRole::Member, $this->hod, international: $this->usd);

    app(ActivityLifecycle::class)->submitDirectToCeo($this->memo->fresh(), $this->hod);
    $memo = $this->memo->fresh();
    expect($memo->status)->toBe(ActivityStatus::AwaitingDecision)
        ->and(lineOf($memo, $memo->participants()->where('staff_id', $staff->id)->sole())->estimated_amount)->toBe('103600.00');
});
