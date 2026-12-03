<?php

use App\Contracts\SmsGateway;
use App\Enums\ActivityStatus;
use App\Enums\ParticipantRole;
use App\Enums\PreparationCapacity;
use App\Enums\ReviewOffice;
use App\Enums\SigningAction;
use App\Exceptions\ActivityWorkflowException;
use App\Livewire\MemoRequest;
use App\Livewire\Memos\Board;
use App\Livewire\Memos\Show as MemoPage;
use App\Mail\AlertMessage;
use App\Models\Activity;
use App\Models\ActivityCategory;
use App\Models\Constituency;
use App\Models\CostCategory;
use App\Models\County;
use App\Models\Department;
use App\Models\OutboundMessage;
use App\Models\SigningEvent;
use App\Models\Staff;
use App\Models\SubmissionLink;
use App\Services\ActivityEditor;
use App\Services\ActivityLifecycle;
use App\Services\DelegatedMemos;
use App\Services\MemoDocument;
use App\Services\MemoTracker;
use App\Services\SubmissionLinkService;
use Database\Seeders\SettingsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;

/** Keeps every SMS sent during a delegated-memo test. */
function delegatedSmsOutbox(): object
{
    $outbox = new class implements SmsGateway
    {
        /** @var list<array{0: string, 1: string}> */
        public array $sent = [];

        public function send(string $mobile, string $message): ?string
        {
            $this->sent[] = [$mobile, $message];

            return null;
        }

        public function last(): string
        {
            return end($this->sent)[1] ?? '';
        }
    };
    app()->instance(SmsGateway::class, $outbox);

    return $outbox;
}

/** The six-digit code in the last SMS. */
function codeFrom(object $outbox): string
{
    preg_match('/code is (\d{6})/', $outbox->last(), $m);

    return $m[1];
}

beforeEach(function () {
    Storage::fake('local');
    $this->seed(SettingsSeeder::class);
    Mail::fake();
    $this->sms = delegatedSmsOutbox();
    $this->memos = app(DelegatedMemos::class);
    $this->ict = Department::query()->where('name', 'ICT')->firstOrFail();
    $this->hod = headOfDepartment($this->ict);
    $this->cos = chiefOfStaff();
    $this->officer = Staff::factory()->create(['name' => 'Kevin Preparer', 'email' => 'kevin.preparer@ngcdf.go.ke', 'phone' => '0722000333', 'department_id' => $this->ict->id]);
    $this->teamMate = Staff::factory()->create(['name' => 'Lucy Teammate', 'department_id' => $this->ict->id, 'job_grade' => '6']);
});

/** The officer opens the link and types the code they were sent. */
function openAsOfficer(object $test, SubmissionLink $link): void
{
    $test->memos->sendCode($link);
    $test->memos->verify($link->fresh(), codeFrom($test->sms));
}

/** The officer's page, opened with the code confirmed. */
function openAsOfficerPage(object $test, string $url): Testable
{
    $page = Livewire::withCookie(config('privacy.cookie'), visitorPrivacyConsent())->test(MemoRequest::class, ['token' => basename($url)])->call('sendCode');

    return $page->set('code', codeFrom($test->sms))->call('verify');
}

/** @return array<string, mixed> */
function delegatedDetails(array $overrides = []): array
{
    $county = County::query()->where('name', 'Kisumu')->firstOrFail();

    return $overrides + [
        'title' => 'Network support visits, Kisumu County',
        'purpose' => 'Restore connectivity at the constituency offices.',
        'justification' => 'Four offices have been offline since October.',
        'approval_request' => 'This is to seek your authority for the visits and their budget.',
        'activity_category_id' => ActivityCategory::query()->value('id'),
        'start_date' => today()->addDays(20)->toDateString(),
        'days' => 3,
        'county_id' => $county->id,
        'venue' => 'Kisumu Central NG-CDF office',
    ];
}

/** A memo the officer has prepared and submitted to the Head. */
function submittedDelegatedMemo(object $test): array
{
    [$link] = $test->memos->request($test->hod, $test->officer, 'The Kisumu network visits', 7);
    openAsOfficer($test, $link);
    $memo = $test->memos->saveDetails($link->fresh(), delegatedDetails());
    $test->memos->addOfficers($link->fresh(), [$test->teamMate->id], ParticipantRole::Lead);
    $test->memos->submit($link->fresh());

    return [$link->fresh(), $memo->fresh()];
}

it('sends the officer a secure link that opens only after a code sent to them', function () {
    [$link, $url] = $this->memos->request($this->hod, $this->officer, 'The Kisumu network visits', 7);
    $token = basename($url);

    expect($link)->kind->toBe(SubmissionLink::KIND_DELEGATED)->staff_id->toBe($this->officer->id)->department_id->toBe($this->ict->id)->created_by->toBe($this->hod->id)
        ->and($link->token_hash)->toBe(hash('sha256', $token))
        ->and(SubmissionLink::query()->where('token_hash', $token)->exists())->toBeFalse()
        ->and($link->expires_at->toDateString())->toBe(today()->addDays(7)->toDateString())
        ->and($this->sms->sent[0][0])->toBe('+254722000333')
        ->and($this->sms->sent[0][1])->toContain('The Head of ICT has asked you to prepare an activity memo')->toContain($url)->not->toContain('Kisumu');
    Mail::assertSent(AlertMessage::class, fn (AlertMessage $m) => $m->hasTo('kevin.preparer@ngcdf.go.ke') && ! $m->forAccount);

    // Before the code, the page shows nothing of the memo and nothing can be saved.
    Livewire::withCookie(config('privacy.cookie'), visitorPrivacyConsent())->test(MemoRequest::class, ['token' => $token])->assertSee('Confirm it is you')->assertDontSee('The Kisumu network visits');
    expect(fn () => $this->memos->saveDetails($link, delegatedDetails()))->toThrow(AuthorizationException::class);

    $this->memos->sendCode($link);
    expect(fn () => $this->memos->verify($link->fresh(), codeFrom($this->sms) === '000000' ? '111111' : '000000'))->toThrow(ActivityWorkflowException::class, 'not right')
        ->and($link->fresh()->otp_attempts)->toBe(1);
    $this->memos->verify($link->fresh(), codeFrom($this->sms));

    expect($this->memos->isVerified($link->fresh()))->toBeTrue()->and($link->fresh()->otp_hash)->toBeNull()
        ->and(OutboundMessage::query()->where('kind', 'memo_request_code')->pluck('body')->every(fn ($b) => str_contains($b, '******') && ! preg_match('/\b\d{6}\b/', $b)))->toBeTrue();
    session()->flush();
    expect($this->memos->isVerified($link->fresh()))->toBeFalse();
});

it('limits codes, wrong guesses and expired codes', function () {
    [$link] = $this->memos->request($this->hod, $this->officer, null, 7);

    $this->memos->sendCode($link);
    $this->memos->sendCode($link);
    $this->memos->sendCode($link);
    expect(fn () => $this->memos->sendCode($link))->toThrow(ActivityWorkflowException::class, 'Three codes have been sent');

    $link->forceFill(['otp_attempts' => DelegatedMemos::CODE_ATTEMPTS])->saveQuietly();
    expect(fn () => $this->memos->verify($link->fresh(), codeFrom($this->sms)))->toThrow(ActivityWorkflowException::class, 'Too many wrong codes');

    $link->forceFill(['otp_attempts' => 0, 'otp_expires_at' => now()->subMinute()])->saveQuietly();
    expect(fn () => $this->memos->verify($link->fresh(), codeFrom($this->sms)))->toThrow(ActivityWorkflowException::class, 'expired');
});

it('lets the officer prepare the memo for the Head, once, and submit it to them', function () {
    [$link] = $this->memos->request($this->hod, $this->officer, null, 7);
    openAsOfficer($this, $link);

    $memo = $this->memos->saveDetails($link->fresh(), delegatedDetails());
    $again = $this->memos->saveDetails($link->fresh(), delegatedDetails(['title' => 'Network support visits, Kisumu']));

    expect($again->id)->toBe($memo->id)
        ->and($memo->fresh())
        ->status->toBe(ActivityStatus::Draft)->title->toBe('Network support visits, Kisumu')
        ->organising_department_id->toBe($this->ict->id)->created_by->toBe($this->hod->id)->responsible_hod_id->toBe($this->hod->id)
        ->prepared_by_staff_id->toBe($this->officer->id)->submitted_by_name->toBe('Kevin Preparer')
        ->and($memo->locations()->sole()->venue)->toBe('Kisumu Central NG-CDF office');

    $this->memos->addOfficers($link->fresh(), [$this->teamMate->id], ParticipantRole::Lead);
    expect($memo->costs()->where('is_computed', true)->exists())->toBeTrue();

    // The Head cannot change it while the officer has it.
    expect(fn () => app(ActivityEditor::class)->update($memo->fresh(), ['title' => 'Mine now'], $this->hod))->toThrow(ActivityWorkflowException::class, 'Kevin Preparer is preparing this memo')
        ->and(fn () => app(ActivityLifecycle::class)->submitForReview($memo->fresh(), $this->hod, ReviewOffice::ChiefOfStaff))->toThrow(ActivityWorkflowException::class, 'still preparing');

    $this->memos->submit($link->fresh());

    expect($memo->fresh()->status)->toBe(ActivityStatus::WithHod)
        ->and($link->fresh()->isUsable())->toBeFalse()
        ->and($memo->statusHistory()->reorder('id', 'desc')->first())->actor_name->toBe('Kevin Preparer')->user_id->toBeNull()
        ->and($this->hod->notifications()->where('data->kind', 'prepared_for_hod')->count())->toBe(1)
        ->and(OutboundMessage::query()->where('user_id', $this->hod->id)->where('kind', 'prepared_for_hod')->exists())->toBeTrue()
        ->and(fn () => $this->memos->submit($link->fresh()))->toThrow(ActivityWorkflowException::class, 'submitted to the Head');
    expect(app(MemoTracker::class)->query($this->hod, 'from_staff')->pluck('id')->all())->toBe([$memo->id])
        ->and(app(MemoTracker::class)->actionCount($this->hod))->toBe(1);
});

it('lets the Head return the memo to the officer with comments, who corrects and resubmits it through a new link', function () {
    [$oldLink, $memo] = submittedDelegatedMemo($this);

    $this->memos->returnToPreparer($memo, 'Add the programme for each day.', $this->hod);

    $newLink = SubmissionLink::query()->delegated()->where('activity_id', $memo->id)->whereNull('revoked_at')->whereNull('completed_at')->sole();
    expect($memo->fresh())->status->toBe(ActivityStatus::ReturnedToPreparer)->status_reason->toBe('Add the programme for each day.')
        ->and($newLink->id)->not->toBe($oldLink->id)
        ->and($this->sms->last())->toContain("returned memo {$memo->reference} to you")->not->toContain('programme');

    openAsOfficer($this, $newLink);
    Livewire::withCookie(config('privacy.cookie'), visitorPrivacyConsent())->test(MemoRequest::class, ['token' => $newLink->plainToken()])->assertSee('Add the programme for each day.')->assertSet('title', 'Network support visits, Kisumu County');
    $this->memos->saveDetails($newLink->fresh(), delegatedDetails(['notes' => 'Day 1 Kisumu Central; day 2 Kisumu East; day 3 Kisumu West.']));
    $this->memos->submit($newLink->fresh());

    expect($memo->fresh()->status)->toBe(ActivityStatus::WithHod)
        ->and($memo->statusHistory()->pluck('to_status')->map->value->all())->toBe(['draft', 'with_hod', 'returned_to_preparer', 'with_hod']);
});

it('lets the Head decline the memo with a reason, keeping it out of the Office of the CEO\'s declined memos', function () {
    [, $memo] = submittedDelegatedMemo($this);

    expect(fn () => $this->memos->decline($memo, ' ', $this->hod))->toThrow(ActivityWorkflowException::class, 'reason');
    $this->memos->decline($memo, 'Covered by the Q3 maintenance contract.', $this->hod);

    expect($memo->fresh())->status->toBe(ActivityStatus::Declined)->status_reason->toBe('Covered by the Q3 maintenance contract.')
        ->and($memo->fresh()->wasDeclinedByHod())->toBeTrue()
        ->and(app(MemoTracker::class)->query($this->hod, 'declined')->pluck('id')->all())->toBe([$memo->id])
        ->and(app(MemoTracker::class)->query(ceo(), 'declined')->count())->toBe(0)
        ->and($this->sms->last())->toContain("declined memo {$memo->reference}")->not->toContain('Q3');
});

it('lets the Head forward the memo to the Chief of Staff, into the existing review and approval', function () {
    [, $memo] = submittedDelegatedMemo($this);
    // The Head gives the memo its reference and issue date before sending it on.
    app(ActivityEditor::class)->update($memo, ['source_reference' => 'NG-CDF BOARD/ICT/010/2026', 'issued_on' => today()->toDateString()], $this->hod);

    Livewire::actingAs($this->hod)->test(MemoPage::class, ['activity' => $memo->fresh()])
        ->assertSee('Prepared by')->assertSee('Return to the officer')
        ->call('openHodAction', 'showForward')->set('note', 'Reviewed; please proceed.')
        ->call('forwardForReview')->assertHasNoErrors();

    $memo = $memo->fresh();
    expect($memo)->status->toBe(ActivityStatus::UnderReview)->review_office->toBe(ReviewOffice::ChiefOfStaff)
        ->and($memo->statusHistory()->reorder('id', 'desc')->first())->user_id->toBe($this->hod->id)->reason->toContain('Reviewed by the Head of Department and forwarded, on behalf of Kevin Preparer, for review by the Chief of Staff')
        ->and($this->cos->notifications()->where('data->kind', 'submitted_for_review')->count())->toBe(1);

    app(ActivityLifecycle::class)->forward($memo, $this->cos);
    expect($memo->fresh()->status)->toBe(ActivityStatus::AwaitingDecision);
});

it('never lets a link be used to act as the Head, for another department or after it ends', function () {
    [$link, $url] = $this->memos->request($this->hod, $this->officer, null, 7);
    $token = basename($url);
    $otherHead = headOfDepartment(Department::query()->where('name', 'Supply Chain')->firstOrFail());

    // Only the Head of the department, and only their own links.
    expect(fn () => $this->memos->request($this->cos, $this->officer, null, 7))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->memos->revoke($link, $otherHead))->toThrow(AuthorizationException::class)
        ->and(fn () => $this->memos->request($this->hod, $this->officer, null, 45))->toThrow(ActivityWorkflowException::class, 'from 1 to 30 days')
        ->and(app(SubmissionLinkService::class)->find($token))->toBeNull();

    // The link opens nothing of the officer's account or the Head's: no session, no other memos.
    $this->get(route('memo-request.show', $token))->assertRedirect(route('privacy.statement'));
    $this->withCookie(config('privacy.cookie'), visitorPrivacyConsent())->get(route('memo-request.show', $token))->assertOk()->assertSee('Confirm it is you');
    $this->assertGuest();
    $this->get(route('memos.index'))->assertRedirect();

    // Revoked or expired, it stops at once.
    $this->memos->revoke($link, $this->hod);
    expect(fn () => $this->memos->sendCode($link->fresh()))->toThrow(ActivityWorkflowException::class, 'withdrawn');
    [$expiring] = $this->memos->request($this->hod, $this->officer, null, 1);
    $expiring->forceFill(['expires_at' => now()->subMinute()])->saveQuietly();
    expect(fn () => $this->memos->sendCode($expiring->fresh()))->toThrow(ActivityWorkflowException::class, 'expired');

    // If the Head who sent it no longer heads the department, the link cannot be used.
    [$link2] = $this->memos->request($this->hod, $this->officer, null, 7);
    openAsOfficer($this, $link2);
    $this->hod->update(['is_active' => false]);
    expect(fn () => $this->memos->saveDetails($link2->fresh(), delegatedDetails()))->toThrow(ActivityWorkflowException::class, 'no longer heads the department');
});

it('takes the officer through the memo page: code, details, team, cost and submission', function () {
    [, $url] = $this->memos->request($this->hod, $this->officer, 'The Kisumu network visits', 7);
    $details = delegatedDetails();
    $page = Livewire::withCookie(config('privacy.cookie'), visitorPrivacyConsent())->test(MemoRequest::class, ['token' => basename($url)])
        ->call('sendCode')->assertSee('Code sent to');

    $page->set('code', codeFrom($this->sms))->call('verify')->assertHasNoErrors()
        ->assertSee('The Kisumu network visits')
        ->assertSee('Continue to step 2')->assertSee('Opens when the required fields in step 1 are filled in.')
        // Step 1: the required fields are needed before step 2 opens, as on the Head's own memo.
        ->set('title', $details['title'])->call('continueToDates')->assertHasErrors(['purpose', 'justification', 'expected_outputs', 'risks', 'approval_request'])->assertHasNoErrors(['notes'])->assertSet('aboutDone', false)
        ->fill(memoAbout(['title' => $details['title'], 'purpose' => $details['purpose'], 'justification' => $details['justification']]))
        ->call('continueToDates')->assertHasNoErrors()->assertSet('aboutDone', true)->assertDispatched('builder-go', id: 'step-dates')
        ->set('start_date', $details['start_date'])->set('end_date', Carbon::parse($details['start_date'])->addDays(2)->toDateString())
        ->set('county_id', (string) $details['county_id'])->set('venue', $details['venue'])
        // Every part of the location is required (10 November 2026).
        ->call('save')->assertHasErrors(['constituency_id'])
        ->set('constituency_id', (string) Constituency::query()->where('county_id', $details['county_id'])->value('id'))
        ->call('save')->assertHasNoErrors()->assertDispatched('builder-go', id: 'step-team')
        ->assertSee('Add to team')
        ->set('staffSearch', 'Lucy')->assertSee('Lucy Teammate')
        ->set('picked', [$this->teamMate->id])->call('addOfficers')->assertHasNoErrors()
        ->set('costCategory', (string) CostCategory::query()->where('code', 'fuel')->value('id'))->set('costAmount', '8,000')->call('addCost')->assertHasNoErrors()
        ->assertSee('Preview the memo')
        ->assertSee('DSA 4 nights')
        // Changing the days saves at once and recalculates the allowances: 5 days pay 6 nights.
        ->set('end_date', Carbon::parse($details['start_date'])->addDays(4)->toDateString())->assertHasNoErrors()->assertSee('DSA 6 nights')
        ->set('confirmSubmit', true)->call('submit')->assertHasErrors(['signer'])
        ->set('signer', 'hod')->call('submit')->assertSee('Submitted');

    $memo = SubmissionLink::query()->delegated()->sole()->memo;
    expect($memo->status)->toBe(ActivityStatus::WithHod)->and($memo->participants()->count())->toBe(1)
        ->and($memo->costs()->whereHas('category', fn ($q) => $q->where('code', 'fuel'))->value('estimated_amount'))->toBe('8000.00');
});

// ── Preparation capacity, FROM / PREPARED BY, officer signing and participants (3 December 2026) ──

/** A memo an officer has saved (details and a team mate), not yet submitted, under the capacity the Head chose. */
function preparedUnderCapacity(object $test, PreparationCapacity $capacity, array $details = []): array
{
    [$link] = $test->memos->request($test->hod, $test->officer, 'The Kisumu network visits', 7, capacity: $capacity);
    openAsOfficer($test, $link);
    $memo = $test->memos->saveDetails($link->fresh(), delegatedDetails($details));
    $test->memos->addOfficers($link->fresh(), [$test->teamMate->id], ParticipantRole::Lead);

    return [$link->fresh(), $memo->fresh()];
}

/** The memo, as the Head would forward it: reference and issue date given. */
function forwardedByHead(object $test, $memo): void
{
    app(ActivityEditor::class)->update($memo->fresh(), ['source_reference' => 'NG-CDF BOARD/ICT/010/2026', 'issued_on' => today()->toDateString()], $test->hod);
    app(ActivityLifecycle::class)->submitForReview($memo->fresh(), $test->hod, ReviewOffice::ChiefOfStaff);
}

it('makes the Head say in what capacity the officer prepares the memo, and keeps it from the officer', function () {
    $page = Livewire::actingAs($this->hod)->test(Board::class)->call('openRequest')->call('pickRequestStaff', $this->officer->id);

    $page->call('sendRequest')->assertHasErrors(['requestCapacity']);
    expect(SubmissionLink::query()->delegated()->count())->toBe(0);

    $page->set('requestCapacity', 'for_officer')->call('sendRequest')->assertHasNoErrors();
    $link = SubmissionLink::query()->delegated()->sole();
    expect($link->preparation_capacity)->toBe(PreparationCapacity::ForOfficer);

    // Whatever the officer's page sends, the memo takes the Head's choice (the field is not one the officer can write).
    openAsOfficer($this, $link);
    $memo = $this->memos->saveDetails($link->fresh(), delegatedDetails(['preparation_capacity' => 'on_behalf_of_hod']));
    expect($memo->fresh()->preparation_capacity)->toBe(PreparationCapacity::ForOfficer);
    // A new link for the returned memo keeps it too.
    expect($this->memos->request($this->hod, $this->officer, null, 7)[0]->preparation_capacity)->toBe(PreparationCapacity::OnBehalfOfHod);
});

it('prefills FROM and PREPARED BY from the request, lets the officer change them, and prints them on the memo', function () {
    [$link] = $this->memos->request($this->hod, $this->officer, null, 7, capacity: PreparationCapacity::OnBehalfOfHod);
    $page = Livewire::withCookie(config('privacy.cookie'), visitorPrivacyConsent())->test(MemoRequest::class, ['token' => basename($link->plainToken())])
        ->call('sendCode')->set('code', codeFrom($this->sms))->call('verify')
        ->assertSet('memo_from', $this->hod->signingDesignation())->assertSet('memo_prepared_by', 'Kevin Preparer')
        ->assertSee('data-capacity="on_behalf_of_hod"', false);

    $details = delegatedDetails();
    $page->fill(memoAbout(['title' => $details['title'], 'purpose' => $details['purpose'], 'justification' => $details['justification'], 'memo_from' => 'Ag. Director, ICT', 'memo_prepared_by' => 'Jane Wanjiru']))
        ->set('memo_from', '')->call('continueToDates')->assertHasErrors(['memo_from'])
        ->set('memo_from', 'Ag. Director, ICT')->call('continueToDates')->assertHasNoErrors();

    $memo = $this->memos->saveDetails($link->fresh(), $details + ['memo_from' => 'Ag. Director, ICT', 'memo_prepared_by' => 'Jane Wanjiru'])->fresh();
    $data = app(MemoDocument::class)->data($memo);

    expect($memo->memo_from)->toBe('Ag. Director, ICT')->and($memo->memo_prepared_by)->toBe('Jane Wanjiru')
        ->and($data['from'])->toBe('Ag. Director, ICT');

    // For the officer's own activity the default FROM is their own post, not the Head's.
    [$own] = $this->memos->request($this->hod, Staff::factory()->create(['name' => 'Own Activity', 'email' => 'own.activity@ngcdf.go.ke', 'phone' => '0722000444', 'department_id' => $this->ict->id]), null, 7, capacity: PreparationCapacity::ForOfficer);
    $ownPage = Livewire::withCookie(config('privacy.cookie'), visitorPrivacyConsent())->test(MemoRequest::class, ['token' => basename($own->plainToken())])
        ->call('sendCode')->set('code', codeFrom($this->sms))->call('verify');
    expect($ownPage->get('memo_from'))->not->toBe($this->hod->signingDesignation())->and($ownPage->get('memo_prepared_by'))->toBe('Own Activity');
});

it('lets the officer sign in their own name on a memo prepared for the Head, and keeps that signature when the Head forwards it', function () {
    [$link, $memo] = preparedUnderCapacity($this, PreparationCapacity::OnBehalfOfHod, ['memo_prepared_by' => 'Kevin Preparer']);
    $this->memos->submit($link, true);

    $memo = $memo->fresh();
    $event = SigningEvent::query()->where('activity_id', $memo->id)->sole();
    expect($memo->officer_signs)->toBeTrue()->and($event->user_id)->toBeNull()->and($event->staff_id)->toBe($this->officer->id)
        ->and($event->action)->toBe(SigningAction::Prepared)->and($event->signer_name)->toBe('Kevin Preparer');

    forwardedByHead($this, $memo);

    $prepared = collect(app(MemoDocument::class)->data($memo->fresh())['signatures'])->firstWhere('label', 'Prepared by');
    expect($prepared['name'])->toBe('Kevin Preparer')->and($prepared['designation'])->toContain('on behalf of')
        ->and($prepared['signed']['valid'])->toBeTrue()->and($prepared['signed']['by_code'])->toBeTrue();
    // The Head's forwarding is recorded as theirs, but does not replace the officer's signature on the memo.
    expect(SigningEvent::query()->where('activity_id', $memo->id)->whereNotNull('user_id')->count())->toBe(1);
});

it('leaves the signing to the Head when the officer chooses so, and says who prepared the memo', function () {
    [$link, $memo] = preparedUnderCapacity($this, PreparationCapacity::OnBehalfOfHod);
    $this->memos->submit($link, false);
    expect($memo->fresh()->officer_signs)->toBeFalse()->and(SigningEvent::query()->count())->toBe(0);

    forwardedByHead($this, $memo);

    $prepared = collect(app(MemoDocument::class)->data($memo->fresh())['signatures'])->firstWhere('label', 'Prepared by');
    expect($prepared['name'])->toBe($this->hod->name)->and($prepared['prepared_note'])->toContain('Prepared for the Head of Department by')->toContain('Kevin Preparer')
        ->and($prepared['signed']['valid'])->toBeTrue()->and($prepared['signed']['by_code'])->toBeFalse();
});

it('always has the officer sign a memo for their own activity, whatever the page sends', function () {
    [$link, $memo] = preparedUnderCapacity($this, PreparationCapacity::ForOfficer);
    $this->memos->submit($link, false);

    $prepared = collect(app(MemoDocument::class)->data($memo->fresh())['signatures'])->firstWhere('label', 'Prepared by');
    expect($memo->fresh()->officer_signs)->toBeTrue()->and($prepared['name'])->toBe('Kevin Preparer')
        ->and($prepared['designation'])->not->toContain('on behalf of')->and($prepared['signed']['valid'])->toBeTrue();
});

it('asks the officer for a fresh code before they sign, and counts a wrong one', function () {
    config(['activities.signing.step_up' => true]);
    [$link, $memo] = preparedUnderCapacity($this, PreparationCapacity::ForOfficer);

    expect(fn () => $this->memos->submit($link->fresh(), true, ''))->toThrow(ActivityWorkflowException::class, 'enter the code');
    $this->memos->sendSigningCode($link->fresh());
    $code = codeFrom($this->sms);
    expect(fn () => $this->memos->submit($link->fresh(), true, $code === '000000' ? '111111' : '000000'))->toThrow(ActivityWorkflowException::class, 'not right')
        ->and($link->fresh()->otp_attempts)->toBe(1)->and($memo->fresh()->status)->toBe(ActivityStatus::Draft);

    $this->memos->submit($link->fresh(), true, $code);
    expect($memo->fresh()->status)->toBe(ActivityStatus::WithHod)->and(SigningEvent::query()->sole()->auth_method)->toBe('link_code');
});

it('shows the signature as outdated once the memo changes after the officer signed', function () {
    [$link, $memo] = preparedUnderCapacity($this, PreparationCapacity::ForOfficer);
    $this->memos->submit($link, true);
    app(ActivityEditor::class)->update($memo->fresh(), ['purpose' => 'A different purpose altogether.'], $this->hod);

    $prepared = collect(app(MemoDocument::class)->data($memo->fresh())['signatures'])->firstWhere('label', 'Prepared by');
    expect($prepared['signed']['valid'])->toBeFalse();
});

it('gives the officer external participants and groups by number, as on the Head\'s own memo page, and prints them on the memo', function () {
    [$link, $memo] = preparedUnderCapacity($this, PreparationCapacity::OnBehalfOfHod);
    $page = Livewire::withCookie(config('privacy.cookie'), visitorPrivacyConsent())->test(MemoRequest::class, ['token' => basename($link->plainToken())])
        ->call('sendCode')->set('code', codeFrom($this->sms))->call('verify')
        ->assertSee('Add an external participant')->assertSee('Add a group by number');

    $page->call('openExternal')->set('externalName', 'Dr. Jane Consultant')->set('externalOrganisation', 'KICD')->set('role', 'member')->call('addExternal')->assertHasNoErrors()
        ->set('groupLabel', 'Fund Account Managers')->set('groupCount', '10')->set('groupGrade', '6')->set('role', 'member')->call('addGroup')->assertHasNoErrors();

    $memo = $memo->fresh();
    expect($memo->participants()->where('is_external', true)->where('external_name', 'Dr. Jane Consultant')->exists())->toBeTrue()
        ->and($memo->participants()->where('group_label', 'Fund Account Managers')->value('headcount'))->toBe(10);

    $html = view('memos.document', app(MemoDocument::class)->data($memo))->render();
    expect($html)->toContain('Dr. Jane Consultant')->toContain('Fund Account Managers');
});

it('does not let the participants of another link or a submitted memo be changed through the officer page', function () {
    [$link, $memo] = preparedUnderCapacity($this, PreparationCapacity::OnBehalfOfHod);
    $this->memos->submit($link, false);

    expect(fn () => $this->memos->addGroup($link->fresh(), ['group_label' => 'Late', 'headcount' => 3, 'job_grade' => '6'], ParticipantRole::Member))->toThrow(ActivityWorkflowException::class);
});

it('autosaves the officer\'s step 1 once the memo exists, and never before', function () {
    [$link, $url] = $this->memos->request($this->hod, $this->officer, 'Autosave check', 7);
    $page = openAsOfficerPage($this, $url);
    $page->set('title', 'Typed before the first save')->call('autosave');
    expect(Activity::query()->count())->toBe(0);

    $this->memos->saveDetails($link->fresh(), delegatedDetails());
    $page = openAsOfficerPage($this, $url);
    $page->set('justification', '<p>Typed later</p>')->set('memo_from', 'Officer A')->call('autosave')->assertHasNoErrors();

    expect(Activity::sole())->justification->toBe('<p>Typed later</p>')->memo_from->toBe('Officer A');
});

it('lets the officer type the memo number or leave it to the system (3 Dec 2026)', function () {
    [$link, $memo] = preparedUnderCapacity($this, PreparationCapacity::OnBehalfOfHod);
    $page = Livewire::withCookie(config('privacy.cookie'), visitorPrivacyConsent())->test(MemoRequest::class, ['token' => basename($link->plainToken())])
        ->call('sendCode')->set('code', codeFrom($this->sms))->call('verify')
        ->assertSee('Let the system give it')->assertSee('I will type it');

    // Typing is chosen but left empty: refused. Then typed: kept as it is, and the memo takes no system number.
    $page->set('reference_mode', 'own')->set('source_reference', '')->call('autosave');
    expect($memo->fresh()->own_reference)->toBeFalse();
    $page->set('source_reference', 'ICT/Kisumu/2026/7')->call('autosave');
    expect($memo->fresh())->own_reference->toBeTrue()->source_reference->toBe('ICT/Kisumu/2026/7')->memoReference()->toBe('ICT/Kisumu/2026/7');

    // Back to the system's number.
    $page->set('reference_mode', 'system')->call('autosave');
    expect($memo->fresh())->own_reference->toBeFalse()->source_reference->toBeNull();
});
