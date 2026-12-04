<?php

use App\Enums\ActivityStatus;
use App\Exceptions\ActivityWorkflowException;
use App\Livewire\Activities\Form;
use App\Livewire\Memos\Show as MemoPage;
use App\Livewire\Memos\Team;
use App\Livewire\StaffList;
use App\Models\Activity;
use App\Models\ActivityDocument;
use App\Models\Department;
use App\Models\Staff;
use App\Models\User;
use App\Services\ActivityEditor;
use App\Services\ActivityLifecycle;
use App\Services\AppSettings;
use App\Services\DocumentStore;
use App\Services\MemoDocument;
use App\Services\StaffRecords;
use App\Support\FileName;
use App\Support\RichText;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Livewire\Livewire;

beforeEach(function () {
    Storage::fake('local');
    $this->ict = Department::query()->where('name', 'ICT')->firstOrFail();
    $this->hr = Department::query()->where('name', 'Human Resources')->firstOrFail();
});

// ── Rich text ────────────────────────────────────────────────────

it('keeps the formatting the editor offers and drops everything else', function () {
    $dirty = '<p style="text-align: center; color: red; margin-left: 40px">Hello <b>bold</b> and <i>italic</i> <span style="font-size:99px">text</span></p>'
        .'<script>alert(1)</script><ul><li onclick="x()">One</li></ul><a href="javascript:alert(1)">link</a><img src="x" onerror="y()">'
        .'<table><thead><tr><th>A</th></tr></thead><tbody><tr><td>1</td></tr></tbody></table><div>Plain div</div>';
    $clean = RichText::clean($dirty);

    expect($clean)->toContain('<p style="text-align: center; margin-left: 30pt">')->toContain('<strong>bold</strong>')->toContain('<em>italic</em>')
        ->toContain('<ul><li>One</li></ul>')->toContain('<table><thead><tr><th>A</th></tr></thead><tbody><tr><td>1</td></tr></tbody></table>')->toContain('<p>Plain div</p>')
        ->not->toContain('script')->not->toContain('onclick')->not->toContain('onerror')->not->toContain('javascript')->not->toContain('<img')->not->toContain('color')->not->toContain('<span')->not->toContain('<a ')
        ->and($clean)->toContain('link'); // the words of a removed element stay
});

it('treats an editor holding only empty paragraphs as empty, and leaves text saved before the editor as it was', function () {
    expect(RichText::clean('<p><br></p><p>&nbsp;</p>'))->toBe('')->and(RichText::clean('  '))->toBe('')
        ->and(RichText::clean("Train ward officers.\nHand over the new system."))->toBe("Train ward officers.\nHand over the new system.")
        ->and(RichText::isHtml('a < b and c > d'))->toBeFalse()
        ->and(RichText::toHtml("First paragraph.\n\nSecond with a\nline break."))->toBe('<p>First paragraph.</p><p>Second with a<br />'."\n".'line break.</p>')
        ->and(RichText::text('<p>One</p><ul><li>Two</li></ul>'))->toBe('One Two');
});

it('saves a memo\'s formatted sections cleaned, keeps them when it is edited again, and prints them in the memo', function () {
    $hod = headOfDepartment($this->ict);
    $memo = departmentMemo($hod, [
        'purpose' => '<p>Review <strong>all</strong> systems.</p><script>alert(1)</script>',
        'justification' => '<p style="text-align:justify">Systems are due.</p>',
    ]);
    app(ActivityEditor::class)->update($memo, [
        'expected_outputs' => '<ol><li>A report</li><li>Trained staff</li></ol>',
        'risks' => '<p>Delay</p><table><tr><td>Ward</td><td>Count</td></tr></table>',
    ], $hod);
    $memo = $memo->fresh();

    expect($memo->purpose)->toBe('<p>Review <strong>all</strong> systems.</p>')->and($memo->expected_outputs)->toBe('<ol><li>A report</li><li>Trained staff</li></ol>');

    $sections = collect(app(MemoDocument::class)->data($memo)['sections']);
    expect($sections->pluck('heading')->all())->toBe(['Introduction', 'Objectives', 'Expected Outcomes', 'Participants', 'Key Risks to be mitigated'])
        ->and($sections->firstWhere('heading', 'Objectives')['html'])->toContain('<strong>all</strong>')
        ->and($sections->firstWhere('heading', 'Expected Outcomes')['html'])->toContain('<li>Trained staff</li>')
        ->and($sections->firstWhere('heading', 'Key Risks to be mitigated')['html'])->toContain('<table>');

    $html = view('memos.document', app(MemoDocument::class)->data($memo))->render();
    expect($html)->toContain('<strong>all</strong>')->toContain('<li>A report</li>')->toContain('2.0&nbsp;&nbsp;&nbsp;Objectives')->toContain('3.0&nbsp;&nbsp;&nbsp;Expected Outcomes')->toContain('5.0&nbsp;&nbsp;&nbsp;Key Risks')
        ->not->toContain('<script>');
    // And the PDF itself is produced from it.
    expect(app(MemoDocument::class)->pdf($memo)->output())->toStartWith('%PDF');
});

it('prints older plain-text memos as it always did, with Expected Outcomes a section of its own, and Participants from the older text only when there is no team', function () {
    $memo = departmentMemo(headOfDepartment($this->ict), ['purpose' => "Train ward officers.\nHand over the new system."]);
    $memo->participants()->delete();
    $memo->forceFill(['expected_outputs' => 'Officers trained', 'target_audience' => 'Ward officers'])->save();

    $sections = collect(app(MemoDocument::class)->data($memo->fresh())['sections']);
    expect($sections->firstWhere('heading', 'Objectives')['bullets'])->toBe(['Train ward officers.', 'Hand over the new system.'])
        ->and($sections->firstWhere('heading', 'Expected Outcomes')['bullets'])->toBe(['Officers trained'])
        ->and($sections->firstWhere('heading', 'Participants')['paragraphs'])->toBe(['Ward officers']);
});

it('renders the editor on the memo form with its toolbar', function () {
    $hod = headOfDepartment($this->ict);

    Livewire::actingAs($hod)->test(Form::class)
        ->assertSee('aria-label="Bulleted list"', false)->assertSee('aria-label="Insert a table"', false)->assertSee('aria-label="Justify"', false)
        ->assertSee('Objectives')->assertSee('Expected outcomes')->assertDontSee('Participants and stakeholders');
});

// ── File names ───────────────────────────────────────────────────

it('names a memo file after its reference number', function (string $reference, string $expected) {
    expect(FileName::fromReference($reference))->toBe($expected);
})->with([
    ['OCEO/HR/ADM/001/2026', 'OCEO_HR_ADM_001_2026.pdf'],
    ['NG-CDF BOARD/ICT/001/2026-27', 'NG-CDF_BOARD_ICT_001_2026-27.pdf'],
    ['  OCEO\\HR//ADM : 001 *2026?  ', 'OCEO_HR_ADM_001_2026.pdf'],
    ['../../etc/passwd', 'etc_passwd.pdf'],
    ['', 'memo.pdf'],
    ['///', 'memo.pdf'],
]);

it('downloads the generated memo under its normalised reference, whoever generates it', function () {
    $hod = headOfDepartment($this->ict);
    $memo = departmentMemo($hod);
    $memo->forceFill(['memo_number' => 'OCEO/HR/ADM/001/2026'])->save();

    $this->actingAs($hod)->get(route('memos.document', ['activity' => $memo, 'download' => 1]))->assertOk()
        ->assertHeader('content-disposition', 'attachment; filename=OCEO_HR_ADM_001_2026.pdf');
    $this->actingAs(chiefOfStaff())->get(route('memos.document', ['activity' => $memo, 'download' => 1]))->assertOk()
        ->assertHeader('content-disposition', 'attachment; filename=OCEO_HR_ADM_001_2026.pdf');
    // The reference inside the memo is unchanged.
    expect(view('memos.document', app(MemoDocument::class)->data($memo->fresh()))->render())->toContain('OCEO/HR/ADM/001/2026');
});

// ── Staff registration ───────────────────────────────────────────

function registerStaff(object $page, array $over = []): object
{
    $values = $over + ['staff_number' => 'PF9001', 'name' => 'New Recruit', 'email' => 'new.recruit@ngcdf.go.ke', 'phone' => '0712345678'];

    return $page->call('edit')->set('staff_number', $values['staff_number'])->set('name', $values['name'])->set('email', $values['email'])->set('phone', $values['phone'])
        ->set('form_department_id', (string) ($values['department'] ?? test()->ict->id))->set('employment_type', 'permanent')->set('job_grade', '6')->call('save');
}

it('lets the System Administrator and the Head of the department that keeps the staff register add staff', function (string $who) {
    $user = $who === 'admin' ? User::factory()->admin()->create() : headOfDepartment($this->hr);
    $accounts = User::query()->count();

    registerStaff(Livewire::actingAs($user)->test(StaffList::class))->assertHasNoErrors();

    $staff = Staff::query()->where('staff_number', 'PF9001')->sole();
    expect($staff)->name->toBe('New Recruit')->department_id->toBe($this->ict->id)->is_active->toBeTrue()->created_by->toBe($user->id)
        // Registering staff gives no access to the system.
        ->and(User::query()->count())->toBe($accounts + 0)->and(User::query()->where('email', 'new.recruit@ngcdf.go.ke')->exists())->toBeFalse();
})->with(['admin', 'hr head']);

it('shows a newly registered officer in the team pickers', function () {
    registerStaff(Livewire::actingAs(headOfDepartment($this->hr))->test(StaffList::class));
    $ict = headOfDepartment($this->ict);
    $memo = departmentMemo($ict);

    Livewire::actingAs($ict)->test(Team::class, ['activity' => $memo])->set('showAdd', true)->set('staffSearch', 'New Rec')->assertSee('New Recruit');
});

it('keeps the staff list closed to every other Head, and the HR Head to registration only', function () {
    $other = headOfDepartment($this->ict);
    $hr = headOfDepartment($this->hr);

    $this->actingAs($other)->get(route('staff.index'))->assertForbidden();
    Livewire::actingAs($other)->test(StaffList::class)->assertForbidden();
    $this->actingAs($hr)->get(route('staff.index'))->assertOk();

    $officer = Staff::factory()->create(['department_id' => $this->ict->id]);
    // HR registers and corrects records; position and access stay with the Office of the CEO and the System Administrator.
    Livewire::actingAs($hr)->test(StaffList::class)->call('openPosition', $officer->id)->assertForbidden();
    expect($hr->can('staff.reassign'))->toBeFalse()->and($hr->can('users.manage'))->toBeFalse()->and($hr->can('activities.view'))->toBeFalse();
    // Nor does the Chief of Staff gain the list.
    $this->actingAs(chiefOfStaff())->get(route('staff.index'))->assertForbidden();
});

it('lets the HR Head correct any record, which the Heads of other departments cannot', function () {
    $hr = headOfDepartment($this->hr);
    $officer = Staff::factory()->create(['department_id' => $this->ict->id, 'name' => 'Old Name', 'staff_number' => 'PF7001']);

    expect(app(StaffRecords::class)->mayEdit($hr, $officer))->toBeTrue()->and(app(StaffRecords::class)->mayEdit(headOfDepartment($this->ict), $officer))->toBeFalse();
});

it('follows the department Settings names as keeping the staff register', function () {
    $hr = headOfDepartment($this->hr);
    $ict = headOfDepartment($this->ict);
    $records = app(StaffRecords::class);

    expect($records->mayRegister($hr))->toBeTrue()->and($records->mayRegister($ict))->toBeFalse();

    app(AppSettings::class)->set('hr_department_id', $this->ict->id);

    expect($records->mayRegister($ict))->toBeTrue()->and($records->mayRegister($hr))->toBeFalse();
});

it('refuses a duplicate PF number, email or nameless record', function () {
    $admin = User::factory()->admin()->create();
    Staff::factory()->create(['staff_number' => 'PF5000', 'email' => 'taken@ngcdf.go.ke', 'name' => 'Existing Officer']);

    registerStaff(Livewire::actingAs($admin)->test(StaffList::class), ['staff_number' => 'PF5000', 'email' => 'fresh@ngcdf.go.ke'])->assertHasErrors(['staff_number']);
    registerStaff(Livewire::actingAs($admin)->test(StaffList::class), ['email' => 'Taken@ngcdf.go.ke'])->assertHasNoErrors();
    expect(Staff::query()->where('staff_number', 'PF9001')->exists())->toBeFalse();

    $records = app(StaffRecords::class);
    expect(fn () => $records->save(['staff_number' => 'PF5000', 'name' => 'Again', 'department_id' => $this->ict->id], $admin))->toThrow(ActivityWorkflowException::class, 'already on the staff list')
        ->and(fn () => $records->save(['staff_number' => null, 'name' => 'Casual One', 'employment_type' => 'casual', 'department_id' => $this->ict->id], $admin))->not->toThrow(Throwable::class)
        ->and(fn () => $records->save(['staff_number' => null, 'name' => 'casual one', 'employment_type' => 'casual', 'department_id' => $this->ict->id], $admin))->toThrow(ActivityWorkflowException::class, 'already on the staff list');
});

// ── Deleting a draft ─────────────────────────────────────────────

it('deletes a draft only, on the page and in the service', function () {
    $hod = headOfDepartment($this->ict);
    $draft = departmentMemo($hod);

    Livewire::actingAs($hod)->test(MemoPage::class, ['activity' => $draft])->assertSee('Delete draft')->call('discard');
    expect(Activity::query()->find($draft->id))->toBeNull()->and(Activity::withTrashed()->find($draft->id))->not->toBeNull();

    // A submitted memo has no Delete action, and calling it anyway changes nothing.
    $submitted = departmentMemo($hod, ['source_reference' => 'NG-CDF BOARD/ICT/002/2026']);
    app(ActivityLifecycle::class)->submitForReview($submitted, $hod);
    Livewire::actingAs($hod)->test(MemoPage::class, ['activity' => $submitted->fresh()])->assertDontSee('Delete draft')->call('discard');
    expect(Activity::query()->find($submitted->id))->not->toBeNull();
    expect(fn () => app(ActivityLifecycle::class)->discardDraft($submitted->fresh(), $hod))->toThrow(ActivityWorkflowException::class, 'Only a draft');

    foreach ([ActivityStatus::UnderReview, ActivityStatus::AwaitingDecision, ActivityStatus::Approved, ActivityStatus::WithHod, ActivityStatus::Returned] as $status) {
        $memo = departmentMemo($hod, ['source_reference' => 'NG-CDF BOARD/ICT/'.$status->value.'/2026']);
        $memo->forceFill(['status' => $status])->save();
        expect(fn () => app(ActivityLifecycle::class)->discardDraft($memo->fresh(), chiefOfStaff()))->toThrow(ActivityWorkflowException::class);
        expect(Activity::query()->find($memo->id))->not->toBeNull();
    }
});

it('never lets another department delete a draft, and leaves other memos and staff alone', function () {
    $hod = headOfDepartment($this->ict);
    $draft = departmentMemo($hod);
    $other = departmentMemo($hod, ['source_reference' => 'NG-CDF BOARD/ICT/003/2026']);
    $staffBefore = Staff::query()->count();

    expect(fn () => app(ActivityLifecycle::class)->discardDraft($draft, headOfDepartment($this->hr)))->toThrow(AuthorizationException::class);
    app(ActivityLifecycle::class)->discardDraft($draft, $hod);

    expect(Activity::query()->find($other->id))->not->toBeNull()->and(Staff::query()->count())->toBe($staffBefore);
});

// ── Signature pad ────────────────────────────────────────────────

it('offers black and blue ink on the signature pad, with a thicker pen, and keeps the choice for the session', function () {
    $this->blade('<x-memo.signature-pad model="drawing" />')
        ->assertSee('Black')->assertSee('Blue')->assertSee('aria-label="Ink colour"', false)
        ->assertSee("choose('black')", false)->assertSee("choose('blue')", false)
        ->assertSee("sessionStorage.setItem('oceo.signature.ink'", false)->assertSee('Clear');
});

// ── Autosave of step 1 (3 Dec 2026) ──────────────────────────────

it('saves an unfinished step 1 to the draft as it is typed, without errors or a redirect', function () {
    $hod = headOfDepartment($this->ict);
    $memo = departmentMemo($hod);

    Livewire::actingAs($hod)->test(Form::class, ['activity' => $memo, 'embedded' => true])
        ->set('purpose', '<p>Train <strong>ward</strong> officers</p>')
        ->set('risks', '')
        ->set('notes', 'Typed a moment ago')
        ->call('autosave')
        ->assertHasNoErrors()->assertNoRedirect()
        ->assertSet('autosavedAt', fn ($at) => $at !== '');

    expect($memo->fresh())
        ->purpose->toBe('<p>Train <strong>ward</strong> officers</p>')
        ->risks->toBeNull()
        ->notes->toBe('Typed a moment ago')
        ->status->toBe(ActivityStatus::Draft);
});

it('leaves a blank title and a field that is not valid as last saved', function () {
    $hod = headOfDepartment($this->ict);
    $memo = departmentMemo($hod);
    $title = $memo->title;

    Livewire::actingAs($hod)->test(Form::class, ['activity' => $memo, 'embedded' => true])
        ->set('title', '')->set('notes', str_repeat('x', 5001))->set('purpose', 'A new purpose')
        ->call('autosave')->assertHasNoErrors();

    expect($memo->fresh())->title->toBe($title)->purpose->toBe('A new purpose')->and($memo->fresh()->notes)->not->toBe(str_repeat('x', 5001));
});

it('makes the draft itself once what a draft needs is filled in, and keeps the address so a reload finds it', function () {
    $hod = headOfDepartment($this->ict);
    $about = memoAbout();

    $page = Livewire::actingAs($hod)->test(Form::class, ['embedded' => true])
        ->set('title', $about['title'])->set('activity_category_id', $about['activity_category_id'])
        ->call('autosave');
    // No dates yet: the draft is still made (dates default to today until step 2), so step 1 survives a reload.
    expect(Activity::sole())->title->toBe($about['title'])->status->toBe(ActivityStatus::Draft);

    $page->set('purpose', 'Half a sentence')->call('autosave')->assertHasNoErrors();
    expect(Activity::sole()->purpose)->toBe('Half a sentence');

    // A second autosave changes the same draft, never a second one.
    $page->set('purpose', 'The whole sentence')->call('autosave');
    expect(Activity::query()->count())->toBe(1)->and(Activity::sole()->purpose)->toBe('The whole sentence');
});

it('does not autosave a memo that is no longer a draft, or one someone else changed meanwhile', function () {
    $hod = headOfDepartment($this->ict);
    $memo = departmentMemo($hod);

    $page = Livewire::actingAs($hod)->test(Form::class, ['activity' => $memo, 'embedded' => true]);
    $memo->forceFill(['notes' => 'Saved elsewhere'])->save();
    $memo->touch();
    $this->travel(2)->seconds();
    $memo->touch();

    $page->set('notes', 'Mine')->call('autosave');
    expect($memo->fresh()->notes)->toBe('Saved elsewhere');
});

it('lets a Head remove a wrong attachment before submitting, keeps the file, and refuses once the memo is under review', function () {
    Storage::fake('local');
    $hod = headOfDepartment($this->ict);
    $memo = departmentMemo($hod);
    $store = app(DocumentStore::class);
    $wrong = $store->store($memo, UploadedFile::fake()->create('wrong.pdf', 10, 'application/pdf'), 'other', $hod);
    $right = $store->store($memo, UploadedFile::fake()->create('invitation.pdf', 10, 'application/pdf'), 'other', $hod);

    Livewire::actingAs($hod)->test(MemoPage::class, ['activity' => $memo])->assertSee('wrong.pdf')
        ->call('removeDocument', $wrong->id)->assertHasNoErrors()->assertDontSee('wrong.pdf')->assertSee('invitation.pdf');

    expect($memo->fresh()->documents->pluck('id')->all())->toContain($right->id)->not->toContain($wrong->id)
        ->and(ActivityDocument::withTrashed()->find($wrong->id)->trashed())->toBeTrue()
        ->and(Storage::disk('local')->exists($wrong->path))->toBeTrue();

    app(ActivityLifecycle::class)->submitForReview($memo->fresh(), $hod);
    expect(fn () => app(ActivityEditor::class)->removeDocument($right->fresh(), $hod))->toThrow(ActivityWorkflowException::class);
});
