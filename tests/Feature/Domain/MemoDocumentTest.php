<?php

use App\Enums\DecisionType;
use App\Enums\ParticipantRole;
use App\Enums\ReviewOffice;
use App\Livewire\Activities\Form;
use App\Livewire\Memos\Show as MemoShow;
use App\Models\AccessLog;
use App\Models\ActivityCategory;
use App\Models\CostCategory;
use App\Models\County;
use App\Models\Department;
use App\Models\DsaRate;
use App\Models\Staff;
use App\Models\User;
use App\Services\AccessLogger;
use App\Services\ActivityEditor;
use App\Services\ActivityLifecycle;
use App\Services\AppSettings;
use App\Services\MemoDocument;
use App\Support\FileName;
use App\Support\FinancialYear;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    Storage::fake('local');
    DsaRate::create(['job_grade' => '5', 'amount' => '8400.00', 'effective_from' => '2020-07-01']);
    DsaRate::create(['job_grade' => '3', 'amount' => '14000.00', 'effective_from' => '2020-07-01']);
    $this->ict = Department::query()->where('name', 'ICT')->firstOrFail();
    $this->hod = headOfDepartment($this->ict);
    $this->editor = app(ActivityEditor::class);
    $this->memoDocument = app(MemoDocument::class);

    // A four-day field visit in Kakamega: three officers on one grade, one on another, a shared vehicle and a ticket.
    $this->memo = departmentMemo($this->hod, ['days' => 4, 'risks' => 'Delays if the county is not ready.', 'purpose' => "Train ward officers.\n- Hand over the new system.", 'expected_outputs' => 'Officers trained', 'target_audience' => 'Ward officers', 'memo_sections' => [['heading' => 'Programme', 'body' => 'Day 1 courtesy call; days 2 to 4 site visits.']]]);
    $county = County::query()->where('name', 'Kakamega')->firstOrFail();
    $this->editor->addLocation($this->memo, ['county_id' => $county->id], $this->hod);
    $senior = Staff::factory()->create(['job_grade' => '3', 'department_id' => $this->ict->id]);
    $others = Staff::factory()->count(2)->create(['job_grade' => '5', 'department_id' => $this->ict->id]);
    $this->editor->addStaff($this->memo, [$senior->id, ...$others->pluck('id')->all()], ParticipantRole::Member, $this->hod);
    $this->editor->savePlannedCost($this->memo, ['cost_category_id' => CostCategory::query()->where('code', 'fuel')->value('id'), 'description' => 'Board vehicle', 'estimated_amount' => '30000'], $this->hod);
    $this->editor->savePlannedCost($this->memo, ['cost_category_id' => CostCategory::query()->where('code', 'travel')->value('id'), 'activity_participant_id' => $this->memo->participants()->where('staff_id', $senior->id)->value('id'), 'description' => 'Air ticket', 'estimated_amount' => '35000'], $this->hod);
    $this->memo->refresh();
});

it('builds the memo from what was captured, with every annex total agreeing with the memo', function () {
    $data = $this->memoDocument->data($this->memo);
    $total = 8400_00 * 5 * 3 + 14000_00 * 5 + 30000_00 + 35000_00; // DSA for 5 nights (4 days and the departure night), the vehicle, the ticket

    expect($data['total'])->toBe($total)
        ->and((int) round((float) $this->memo->estimated_total * 100))->toBe($total)
        ->and(array_sum(array_column($data['byCategory'], 'amount')))->toBe($total)
        ->and(array_sum(array_column($data['byDepartment'], 'amount')))->toBe($total)
        ->and(array_sum(array_column($data['detailed'], 'amount')))->toBe($total)
        ->and($data['request'])->toContain('<strong>Kshs.'.number_format(intdiv($total, 100)).'</strong>')->toContain('Annex: A attached hereto')
        ->and(collect($data['sections'])->pluck('heading')->all())->toBe(['Introduction', 'Objectives', 'Expected Outcomes', 'Participants', 'Key Risks to be mitigated', 'Programme'])
        ->and(collect($data['sections'])->firstWhere('heading', 'Key Risks to be mitigated')['bullets'])->toBe(['Delays if the county is not ready.'])
        ->and(collect($data['sections'])->firstWhere('heading', 'Objectives')['bullets'])->toBe(['Train ward officers.', 'Hand over the new system.'])
        // Expected Outcomes and Participants are sections of their own, not lines of the Objectives (3 December 2026).
        ->and(collect($data['sections'])->firstWhere('heading', 'Expected Outcomes')['bullets'])->toBe(['Officers trained'])
        ->and(collect($data['sections'])->firstWhere('heading', 'Participants')['bullets'])->toHaveCount($this->memo->participants()->count())
        ->and(collect($data['sections'])->pluck('number')->all())->toBe(['1.0', '2.0', '3.0', '4.0', '5.0', '6.0']);

    // Three 5 officers on the same DSA are one row of three, like the paper budget.
    $dsa = collect($data['detailed'])->where('item', 'DSA')->where('scale', '5')->sole();
    expect($dsa['pax'])->toBe(3)->and($dsa['days'])->toBe('5')->and($dsa['rate'])->toBe(8400_00)->and($dsa['amount'])->toBe(8400_00 * 5 * 3)
        ->and(collect($data['byDepartment'])->firstWhere('label', 'ICT')['people'])->toBe(4)
        ->and(collect($data['byDepartment'])->firstWhere('label', 'Shared costs (whole activity)')['amount'])->toBe(30000_00)
        ->and(count($data['itinerary']))->toBe(4);
});

it('lists what is missing without inventing it, and blocks submission only on what the memo cannot go without', function () {
    $bare = $this->editor->create(['title' => 'Bare', 'purpose' => 'Test', 'activity_category_id' => ActivityCategory::query()->value('id'), 'start_date' => today()->addDays(9)->toDateString(), 'days' => 2], $this->hod);
    $issues = collect($this->memoDocument->issues($bare));

    expect($issues->where('blocking', true)->pluck('message')->all())->toBe([
        'Give the date the memo is issued.',
        'Write the request for approval (the closing section of the memo).',
        'Write the introduction and justification (section 1.0 of the memo).',
        'Add the venue or location.',
        'Add at least one participant to the team.',
    ])->and($issues->where('blocking', false)->pluck('message')->implode(' '))
        ->toContain('Key risks to be mitigated (section 3.0) is empty.')
        ->toContain('No budget line is chosen')
        ->toContain('The budget has no cost lines yet');

    // The full memo has nothing blocking; the department's own estimate is no longer asked for or compared (10 Nov 2026).
    expect($this->memoDocument->blockingIssues($this->memo))->toBe([])
        ->and(collect($this->memoDocument->issues($this->memo))->pluck('message')->implode(' '))->not->toContain('Your own estimate');
});

it('fills the signature blocks from the audit trail as the memo moves on', function () {
    app(AppSettings::class)->set('acos_forwards_via_cos', 1);
    $lifecycle = app(ActivityLifecycle::class);
    $acos = assistant();
    $cos = chiefOfStaff();
    $ceo = ceo();

    $lifecycle->submitForReview($this->memo, $this->hod, ReviewOffice::AssistantChiefOfStaff);
    $lifecycle->forward($this->memo->fresh(), $acos);
    $lifecycle->forward($this->memo->fresh(), $cos);
    $lifecycle->decide($this->memo->fresh(), DecisionType::Approved, null, $ceo);

    $signatures = collect($this->memoDocument->data($this->memo->fresh())['signatures'])->keyBy('label');

    expect($signatures['Prepared by'])->name->toBe($this->hod->name)->designation->toBe('Head of Department, ICT')
        ->and($signatures['Reviewed & Validated By'])->name->toBe($cos->name)->designation->toBe('Office of the CEO')
        ->and($signatures['Approved by']['name'])->toBe($ceo->name)
        ->and($signatures['Approved by']['date'])->not->toBeNull();
});

it('names both the preparer and the Head of Department on a memo prepared on their behalf', function () {
    $cos = chiefOfStaff();
    $memo = capturedActivity($cos, ['organising_department_id' => $this->ict->id, 'responsible_hod_id' => $this->hod->id, 'responsible_hod_name' => $this->hod->name]);

    $prepared = collect($this->memoDocument->data($memo)['signatures'])->firstWhere('label', 'Prepared by');

    expect($prepared['name'])->toBe($cos->name)
        ->and($prepared['designation'])->toBe('Chief of Staff, on behalf of '.$this->hod->name.', Head of Department, ICT');
});

it('produces the PDF with each annex on its own page, for the department and the Office of the CEO only, and logs every copy', function () {
    $response = $this->actingAs($this->hod)->get(route('memos.document', $this->memo))->assertOk()->assertHeader('content-type', 'application/pdf');
    $pdf = $response->getContent();

    // The memo, then Annex: A and the Participants, each starting a new page, numbered "Page n of N".
    expect(preg_match_all('#/Type\s*/Page[^s]#', $pdf))->toBeGreaterThanOrEqual(3);

    $html = view('memos.document', $this->memoDocument->data($this->memo) + ['user' => $this->hod])->render();
    expect(substr_count($html, 'class="annex"'))->toBe(2)
        ->and($html)->not->toContain('RESTRICTED: FOR THE OFFICE OF THE CEO ONLY')
        ->and($html)->toContain('page-break-before: always')
        ->toContain('INTERNAL MEMO')->toContain('REF NO:')->toContain('NG-CDF BOARD/ICT/001/2026')
        ->toContain('Annex: A')->toContain('Activity Budget Request')->toContain('AMOUNT (KSHS)')->toContain('Participants')
        ->toContain('<li>Delays if the county is not ready.</li>')
        ->toContain('3.0&nbsp;&nbsp;&nbsp;Expected Outcomes')->toContain('4.0&nbsp;&nbsp;&nbsp;Participants')
        ->toContain('6.0&nbsp;&nbsp;&nbsp;Programme')
        ->toContain('7.0&nbsp;&nbsp;&nbsp;Request for approval');

    $this->actingAs($this->hod)->get(route('memos.document', ['activity' => $this->memo, 'download' => 1]))
        ->assertOk()->assertHeader('content-disposition', 'attachment; filename='.FileName::fromReference($this->memo->memo_number ?: ($this->memo->source_reference ?: $this->memo->reference)));
    $this->actingAs(chiefOfStaff())->get(route('memos.document', $this->memo))->assertOk();
    $this->actingAs(headOfDepartment(Department::query()->where('name', '!=', 'ICT')->firstOrFail()))->get(route('memos.document', $this->memo))->assertForbidden();
    $this->actingAs(User::factory()->admin()->create())->get(route('memos.document', $this->memo))->assertForbidden();

    expect(AccessLog::query()->where('subject_id', $this->memo->id)->whereIn('event', [AccessLogger::PRINT, AccessLogger::DOWNLOAD])->count())->toBe(3);
});

it('lets the Head of Department add risks and extra sections, preview the memo, and submit without uploading a signed copy', function () {
    $memo = $this->editor->create(['title' => 'Systems review', 'purpose' => 'Review systems', 'justification' => 'Due this quarter.', 'activity_category_id' => ActivityCategory::query()->value('id'), 'start_date' => today()->addDays(20)->toDateString(), 'days' => 1], $this->hod);
    $this->editor->addLocation($memo, ['venue' => 'Headquarters'], $this->hod);
    $this->editor->addStaff($memo, [Staff::factory()->create()->id], ParticipantRole::Member, $this->hod);

    Livewire::actingAs($this->hod)->test(Form::class, ['activity' => $memo->fresh()])
        ->set('activity_category_id', memoAbout()['activity_category_id'])
        ->fill(memoAbout(['title' => 'Systems review', 'purpose' => 'Review systems', 'justification' => 'Due this quarter.']))
        ->set('risks', 'Systems downtime.')
        ->call('addSection')
        ->call('save')->assertHasErrors(['memo_sections.0.heading', 'memo_sections.0.body'])
        ->set('memo_sections.0.heading', 'Previous review')->set('memo_sections.0.body', 'Done in March.')
        ->call('save')->assertHasErrors(['issued_on'])->assertHasNoErrors(['source_reference'])
        ->set('issued_on', today()->toDateString())
        ->call('save')->assertHasNoErrors();

    expect($memo->fresh())->risks->toBe('Systems downtime.')->memo_sections->toBe([['heading' => 'Previous review', 'body' => 'Done in March.']]);

    Livewire::actingAs($this->hod)->test(MemoShow::class, ['activity' => $memo->fresh()])
        ->assertSee('Ready to submit')->assertSee('Preview memo')->assertSee(route('memos.document', $memo))
        ->call('openSubmit')->call('submit')->assertHasNoErrors();

    expect($memo->fresh()->documents()->count())->toBe(0)
        ->and($memo->fresh()->status->value)->toBe('under_review');
});

it('uses the request for approval the Head typed, and the standard wording only on older memos without one', function () {
    $this->memo->forceFill(['approval_request' => null])->saveQuietly();
    $standard = view('memos.document', $this->memoDocument->data($this->memo) + ['user' => $this->hod])->render();
    expect($standard)->toContain('Therefore, this is to seek your authority');

    Livewire::actingAs($this->hod)->test(Form::class, ['activity' => $this->memo->fresh()])
        ->fill(memoAbout(['approval_request' => "We ask for your approval of the visit.\n\nThe cost is within the vote."]))
        ->set('source_reference', 'NG-CDF BOARD/ICT/003/2026')->set('issued_on', today()->toDateString())
        ->call('save')->assertHasNoErrors();

    $memo = $this->memo->fresh();
    $html = view('memos.document', $this->memoDocument->data($memo) + ['user' => $this->hod])->render();

    expect($memo->approval_request)->toBe("We ask for your approval of the visit.\n\nThe cost is within the vote.")
        ->and($html)->toContain('<p>We ask for your approval of the visit.</p>')->toContain('<p>The cost is within the vote.</p>')
        ->not->toContain('Therefore, this is to seek your authority');
});

it('charges the memo to the budget line chosen', function () {
    $line = approvedBudgetLine($this->ict, FinancialYear::for($this->memo->start_date)->label(), '5000000', '2210300');
    $this->editor->update($this->memo, ['budget_line_id' => $line->id], $this->hod);

    expect($this->memoDocument->data($this->memo->fresh())['request'])->toContain('charged under 2210300 · Domestic travel');
});

it('does not demand an officer when the team is wholly external participants', function () {
    $memo = departmentMemo($this->hod);
    $memo->participants()->delete();
    $this->editor->addExternal($memo->fresh(), ['external_name' => 'Hon. Guest', 'rate_source' => null], ParticipantRole::Member, $this->hod);

    expect(collect($this->memoDocument->blockingIssues($memo->fresh()))->implode(' '))->not->toContain('at least one');
});
