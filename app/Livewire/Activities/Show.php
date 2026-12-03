<?php

namespace App\Livewire\Activities;

use App\Enums\ActivityStatus;
use App\Enums\DecisionType;
use App\Enums\EmploymentType;
use App\Enums\ImprestStatus;
use App\Enums\ParticipantRole;
use App\Enums\ParticipationStatus;
use App\Enums\RateUnit;
use App\Enums\ReviewOffice;
use App\Enums\ReviewRecommendation;
use App\Enums\TravelMode;
use App\Exceptions\ActivityWorkflowException;
use App\Livewire\Concerns\AddsMissingOfficers;
use App\Livewire\Concerns\ConfirmsSigning;
use App\Livewire\Concerns\EntersCostLines;
use App\Livewire\Concerns\EntersExternalParticipants;
use App\Livewire\Concerns\EntersLocations;
use App\Livewire\Concerns\RunsActions;
use App\Livewire\Concerns\SendsInstructions;
use App\Models\Activity;
use App\Models\ActivityDocument;
use App\Models\ActivityLocation;
use App\Models\ActivityParticipant;
use App\Models\Constituency;
use App\Models\CostCategory;
use App\Models\County;
use App\Models\Department;
use App\Models\Directive;
use App\Models\DsaRate;
use App\Models\Office;
use App\Models\ParticipantRelease;
use App\Models\Region;
use App\Models\Staff;
use App\Rules\DsaGrade;
use App\Services\AccessLogger;
use App\Services\ActivityCosting;
use App\Services\ActivityEditor;
use App\Services\ActivityLifecycle;
use App\Services\AppSettings;
use App\Services\BudgetPosition;
use App\Services\DocumentStore;
use App\Services\DsaCalculator;
use App\Services\ParticipantChecks;
use App\Services\ParticipantReleases;
use App\Services\ReportCompliance;
use App\Services\Signing;
use App\Services\StaffVisibility;
use App\Support\FinancialYear;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rule;
use Illuminate\View\View;
use Livewire\Attributes\Layout;
use Livewire\Attributes\Url;
use Livewire\Component;
use Livewire\WithFileUploads;

/**
 * One activity: details, team, costs, decisions, report and history, with
 * every lifecycle action the signed-in user's role allows (FRD 4.1).
 */
#[Layout('layouts.admin')]
class Show extends Component
{
    use AddsMissingOfficers;
    use ConfirmsSigning;
    use EntersCostLines;
    use EntersExternalParticipants;
    use EntersLocations;
    use RunsActions;
    use SendsInstructions;
    use WithFileUploads;

    public Activity $activity;

    #[Url(except: 'overview')]
    public string $tab = 'overview';

    // Which popup is open.
    public bool $showDecide = false;

    public bool $showRecordDecision = false;

    public bool $showPostpone = false;

    public bool $showExtend = false;

    public bool $showCancel = false;

    /** The CEO allows this memo through while its department's reports are overdue (ReportCompliance::override). */
    public bool $showComplianceOverride = false;

    public bool $showComplete = false;

    public bool $showReport = false;

    public bool $showReturnReport = false;

    public bool $showClose = false;

    public bool $showDiscard = false;

    public bool $showAddStaff = false;

    public bool $showAddExternal = false;

    // A group added by number, without names (e.g. 10 FAMs).
    public bool $showAddGroup = false;

    public string $groupLabel = '';

    public string $groupCount = '';

    public string $groupGrade = '';

    /** Changing how an officer or a group is paid. */
    public bool $showRate = false;

    public ?int $rateId = null;

    public bool $showRemoveParticipant = false;

    public bool $showCost = false;

    public bool $showOverride = false;

    public bool $showLocation = false;

    public bool $showDirective = false;

    public bool $showImprest = false;

    public bool $showInstruct = false;

    public bool $showDocument = false;

    public bool $showDays = false;

    public bool $showExplain = false;

    // Memo review: forward, return to the Head of Department, comment.
    public bool $showForward = false;

    public bool $showReturnHod = false;

    public bool $showNote = false;

    public string $reviewText = '';

    public string $recommendation = '';

    /** Reason someone may stay on two overlapping activities (BR-04), for the days and explain popups. */
    public string $overlapReason = '';

    /** Add-officers order: by name, or fewest field days this financial year first (PT-06). */
    public string $staffSort = 'name';

    // Shared form state.
    public string $decision = 'approved';

    public string $comment = '';

    public string $memoReference = '';

    public string $memoDate = '';

    public $scan = null;

    public string $reason = '';

    public string $newStart = '';

    public ?int $newDays = null;

    /** Null by default, set in mount(); see Activities\Form::$days. */
    public ?int $extraDays = null;

    public string $actualDate = '';

    public string $reportReceivedOn = '';

    public string $outputsAchieved = '';

    public string $findings = '';

    public string $recommendations = '';

    public $reportFile = null;

    public string $staffSearch = '';

    /** @var list<int> */
    public array $selectedStaff = [];

    public string $role = 'member';

    /** @var array<int, string> */
    public array $conflictReasons = [];

    /** Add-officers filters. Selection in $selectedStaff survives filter changes. */
    public string $staffDepartment = '';

    public string $staffOffice = '';

    public bool $showSelectedOnly = false;

    /** Used for every selected officer with an overlap who has no reason of their own. */
    public string $sameConflictReason = '';

    public ?int $participantId = null;

    public string $daysStart = '';

    /** Null by default, set in openDays(); see Activities\Form::$days. */
    public string $daysEnd = '';

    public ?int $costId = null;

    public string $costCategoryId = '';

    public string $costParticipantId = '';

    public string $costDescription = '';

    public string $costTravelMode = '';

    public string $overrideAmount = '';

    /** @var array<int, string> cost id => actual */
    public array $actuals = [];

    /** @var array<int, string> cost id => finance reference */
    public array $financeRefs = [];

    public string $locRegion = '';

    public string $locCounty = '';

    public string $locConstituency = '';

    public string $locVenue = '';

    public string $directiveBody = '';

    public string $directiveDepartment = '';

    public string $directiveDue = '';

    public string $imprestReference = '';

    public string $imprestStatus = '';

    public $document = null;

    // Recall, release or reassignment of an officer part-way.
    public bool $showRelease = false;

    public string $releaseKind = 'recall';

    public string $releaseLastDay = '';

    public string $releaseInitiatedBy = '';

    public string $releaseReason = '';

    public string $releaseDestination = '';

    /** @var array<int, string> cost line id => revised planned amount */
    public array $releaseRevised = [];

    public string $releaseRevisionReason = '';

    public string $releaseExtraCategory = '';

    public string $releaseExtraAmount = '';

    public string $releaseExtraDescription = '';

    public function mount(Activity $activity, AccessLogger $log): void
    {
        $this->activity = $activity;
        $this->extraDays = 1;
        $log->log(AccessLogger::VIEW, $activity); // CF-06: every view of an activity
        $this->loadActuals();
    }

    private function loadActuals(): void
    {
        $this->actuals = $this->activity->costs()->pluck('actual_amount', 'id')->map(fn ($v) => $v === null ? '' : (string) $v)->all();
        $this->financeRefs = $this->activity->costs()->pluck('finance_reference', 'id')->map(fn ($v) => (string) $v)->all();
    }

    private function user()
    {
        return Auth::user();
    }

    private function done(?string $message = null, array $warnings = []): void
    {
        $this->reset([
            'showDecide', 'showRecordDecision', 'showPostpone', 'showExtend', 'showCancel', 'showComplianceOverride', 'showComplete', 'showReport', 'showReturnReport', 'showClose', 'showDiscard',
            'showForward', 'showReturnHod', 'showNote', 'reviewText', 'recommendation',
            'showAddStaff', 'showAddExternal', 'showAddGroup', 'groupLabel', 'groupCount', 'groupGrade', 'showRemoveParticipant', 'staffDepartment', 'staffOffice', 'showSelectedOnly', 'sameConflictReason', 'showDays', 'showExplain', 'overlapReason', 'staffSort', 'daysStart', 'daysEnd', 'showCost', 'showOverride', 'showLocation', 'showDirective', 'showImprest', 'showDocument', 'showInstruct', 'instruct', 'instructionNote', 'otherInstructions',
            'signPassword', 'signCode', 'signCodeSentTo',
            'comment', 'memoReference', 'memoDate', 'scan', 'reason', 'newStart', 'newDays', 'extraDays', 'actualDate', 'reportReceivedOn', 'outputsAchieved',
            'findings', 'recommendations', 'reportFile', 'staffSearch', 'selectedStaff', 'conflictReasons', 'role', 'roleOther', ...self::EXTERNAL_FIELDS, 'showRate', 'rateId',
            'participantId', 'costId', 'costCategoryId', 'costParticipantId', 'costDescription', 'costTravelMode', 'overrideAmount',
            'costMethod', 'costUnitRate', 'costPeople', 'costDays', 'costAmount', 'costType', 'costQueue',
            'locRegion', 'locCounty', 'locConstituency', 'locVenue', 'locInternational', 'locCountry', 'directiveBody', 'directiveDepartment', 'directiveDue', 'document',
            'showRelease', 'releaseKind', 'releaseLastDay', 'releaseInitiatedBy', 'releaseReason', 'releaseDestination', 'releaseRevised', 'releaseRevisionReason',
            'releaseExtraCategory', 'releaseExtraAmount', 'releaseExtraDescription',
        ]);
        $this->extraDays = 1;
        $this->activity->refresh();
        $this->loadActuals();
        if ($message) {
            $this->toast($message);
        }
        $this->warn($warnings);
    }

    public function setTab(string $tab): void
    {
        $this->tab = in_array($tab, ['overview', 'team', 'costs', 'decisions', 'report', 'history'], true) ? $tab : 'overview';
    }

    // ── Decisions (7.5) ───────────────────────────────────────────────

    public function openDecide(string $decision): void
    {
        $this->resetSigning();
        $this->reset(['instruct', 'instructionNote', 'otherInstructions']);
        $this->decision = DecisionType::from($decision)->value;
        $this->showDecide = true;
    }

    public function decide(ActivityLifecycle $lifecycle): void
    {
        $this->validate(['comment' => [DecisionType::from($this->decision)->requiresComment() ? 'required' : 'nullable', 'string', 'max:2000']]);
        if (DecisionType::from($this->decision) === DecisionType::Approved) {
            $this->validateInstructions();
        }

        // Approving is signed by the CEO in person: password and code first (ActivityLifecycle checks it again).
        if (! $this->passesSigning($this->activity, DecisionType::from($this->decision) === DecisionType::Approved ? app(Signing::class)->actionFor($this->activity, $this->user(), 'decide') : null)) {
            return;
        }

        if ($this->attempt(fn () => $lifecycle->decide($this->activity, DecisionType::from($this->decision), $this->comment, $this->user()))) {
            // Finance and Procurement only after an approval; a failure here leaves the decision in place.
            if ($this->decision === DecisionType::Approved->value) {
                $this->sendInstructions($this->activity->fresh());
            }
            $this->done('Decision recorded: '.DecisionType::from($this->decision)->label().'.');
        }
    }

    /** The CEO instructs the departments that act on an already approved activity. */
    public function instructDepartments(): void
    {
        if (! $this->hasInstructions()) {
            $this->addError('instruct', 'Tick Finance or Procurement, or add another department.');

            return;
        }

        if ($this->sendInstructions($this->activity)) {
            $this->done();
        }
    }

    public function recordDecision(ActivityLifecycle $lifecycle): void
    {
        $this->validate([
            'decision' => ['required', 'in:approved,declined,returned'],
            'memoReference' => ['required', 'string', 'max:100'],
            'memoDate' => ['required', 'date', 'before_or_equal:today'],
            'scan' => ['required', 'file', 'mimes:pdf,jpg,jpeg,png', 'max:'.config('activities.max_document_kb')],
            'comment' => [DecisionType::from($this->decision)->requiresComment() ? 'required' : 'nullable', 'string', 'max:2000'],
        ], [], ['memoReference' => 'memo reference', 'memoDate' => 'memo date', 'scan' => 'scanned copy']);

        if ($this->attempt(fn () => $lifecycle->recordDecision($this->activity, DecisionType::from($this->decision), $this->comment, $this->memoReference, Carbon::parse($this->memoDate), $this->scan, $this->user()))) {
            $this->done('Decision recorded on the CEO\'s behalf.');
        }
    }

    public function submitForDecision(ActivityLifecycle $lifecycle): void
    {
        $this->forward($lifecycle);
    }

    // ── Memo review ───────────────────────────────────────────────────

    /** Back to Add officers with the officers just added to the staff list ticked (AddsMissingOfficers). */
    protected function missingOfficersAdded(array $staffIds, ?string $search): void
    {
        $this->showAddStaff = true;
        $this->staffSearch = (string) $search;
        $this->selectedStaff = array_values(array_unique([...array_map('intval', $this->selectedStaff), ...$staffIds]));
    }

    public function openForward(): void
    {
        $this->resetSigning();
        $this->resetErrorBag();
        $this->showForward = true;
    }

    /** Forward to the CEO (or to the Chief of Staff, when Settings route the Assistant's memos there). */
    public function forward(ActivityLifecycle $lifecycle): void
    {
        $this->validate($this->reviewRules(required: false));

        if (! $this->passesSigning($this->activity, app(Signing::class)->actionFor($this->activity, $this->user(), 'forward'))) {
            return;
        }

        $where = $this->attempt(fn () => $lifecycle->forward($this->activity, $this->user(), $this->recommendationValue(), $this->reviewText));

        if (is_string($where)) {
            $this->done("Forwarded to {$where}.");
        }
    }

    public function returnToHod(ActivityLifecycle $lifecycle): void
    {
        $this->validate(['reviewText' => ['required', 'string', 'max:2000']], ['reviewText.required' => 'Say what the Head of Department must correct.'], ['reviewText' => 'what to correct']);

        if ($this->attempt(fn () => $lifecycle->returnForCorrection($this->activity, $this->reviewText, $this->user()))) {
            $this->done('Returned to the Head of Department for correction.');
        }
    }

    public function addNote(ActivityLifecycle $lifecycle): void
    {
        $this->validate($this->reviewRules(required: true));

        if ($this->attempt(fn () => $lifecycle->addReviewNote($this->activity, $this->reviewText, $this->recommendationValue(), $this->user()))) {
            $this->done('Comment added.');
        }
    }

    /** @return array<string, list<string>> */
    private function reviewRules(bool $required): array
    {
        return [
            'reviewText' => [$required ? 'required' : 'nullable', 'string', 'max:2000'],
            'recommendation' => ['nullable', 'in:'.implode(',', array_column(ReviewRecommendation::cases(), 'value'))],
        ];
    }

    private function recommendationValue(): ?ReviewRecommendation
    {
        return $this->recommendation !== '' ? ReviewRecommendation::from($this->recommendation) : null;
    }

    // ── Execution (7.6 / 7.7 / 7.8) ───────────────────────────────────

    public function confirmCommencement(ActivityLifecycle $lifecycle): void
    {
        if ($this->attempt(fn () => $lifecycle->confirmCommencement($this->activity, $this->user()))) {
            $this->done('Commencement confirmed.');
        }
    }

    public function postpone(ActivityLifecycle $lifecycle): void
    {
        $this->validate([
            'reason' => ['required', 'string', 'max:1000'],
            'newStart' => ['nullable', 'date'],
            'newDays' => ['nullable', 'integer', 'min:1', 'max:120'],
        ]);

        $warnings = $this->attempt(fn () => $lifecycle->postpone($this->activity, $this->reason, $this->user(), $this->newStart ? Carbon::parse($this->newStart) : null, $this->newDays ? (int) $this->newDays : null));
        if ($warnings !== null) {
            $this->done($this->activity->fresh()->status === ActivityStatus::AwaitingDecision ? 'Postponed beyond tolerance: returned to the CEO for decision.' : 'Postponement recorded.', is_array($warnings) ? $warnings : []);
        }
    }

    public function extend(ActivityLifecycle $lifecycle): void
    {
        $this->validate(['extraDays' => ['required', 'integer', 'min:1', 'max:60'], 'reason' => ['required', 'string', 'max:1000']]);

        $warnings = $this->attempt(fn () => $lifecycle->extend($this->activity, (int) $this->extraDays, $this->reason, $this->user()));
        if ($warnings !== null) {
            $this->done('Extension recorded and costs recalculated.', is_array($warnings) ? $warnings : []);
        }
    }

    public function cancel(ActivityLifecycle $lifecycle): void
    {
        $this->validate(['reason' => ['required', 'string', 'max:1000']]);

        if ($this->attempt(fn () => $lifecycle->cancel($this->activity, $this->reason, $this->user()))) {
            $this->done('Activity cancelled.');
        }
    }

    public function overrideCompliance(ReportCompliance $compliance): void
    {
        $this->validate(['reason' => ['required', 'string', 'max:1000']]);

        if ($this->attempt(fn () => $compliance->override($this->activity, $this->reason, $this->user())) !== null) {
            $this->done('Allowed. The department can submit this memo; your reason is on record.');
        }
    }

    public function complete(ActivityLifecycle $lifecycle): void
    {
        $this->validate(['actualDate' => ['nullable', 'date', 'before_or_equal:today']]);

        if ($this->attempt(fn () => $lifecycle->complete($this->activity, $this->user(), $this->actualDate ? Carbon::parse($this->actualDate) : null))) {
            $this->done('Marked completed. The back-to-office report is due '.$this->activity->fresh()->report_due_on?->format('d M Y').'.');
        }
    }

    public function recordReport(ActivityLifecycle $lifecycle): void
    {
        $data = $this->validate([
            'reportReceivedOn' => ['required', 'date', 'before_or_equal:today'],
            'outputsAchieved' => ['required', 'string', 'max:5000'],
            'findings' => ['nullable', 'string', 'max:5000'],
            'recommendations' => ['nullable', 'string', 'max:5000'],
            'reportFile' => ['nullable', 'file', 'mimes:pdf,doc,docx', 'max:'.config('activities.max_document_kb')],
        ], [], ['reportReceivedOn' => 'date received', 'outputsAchieved' => 'outputs achieved']);

        if ($this->attempt(fn () => $lifecycle->recordReport($this->activity, [
            'received_on' => $data['reportReceivedOn'],
            'outputs_achieved' => $data['outputsAchieved'],
            'findings' => $data['findings'] ?: null,
            'recommendations' => $data['recommendations'] ?: null,
        ], $this->reportFile, $this->user()))) {
            $this->done('Back-to-office report recorded.');
        }
    }

    /** The department's submitted report: accept it, so the activity moves to Report received. */
    public function acceptReport(ActivityLifecycle $lifecycle): void
    {
        if ($this->attempt(fn () => $lifecycle->acceptReport($this->activity, $this->user()))) {
            $this->done('Report accepted. The Head of Department has been told.');
        }
    }

    public function returnReport(ActivityLifecycle $lifecycle): void
    {
        $this->validate(['reason' => ['required', 'string', 'max:2000']], [], ['reason' => 'what needs to be corrected']);

        if ($this->attempt(fn () => $lifecycle->returnReport($this->activity, $this->reason, $this->user()))) {
            $this->done('Report returned to the Head of Department for correction.');
        }
    }

    public function close(ActivityLifecycle $lifecycle): void
    {
        if ($this->attempt(fn () => $lifecycle->close($this->activity, $this->user()))) {
            $this->done('Activity closed. It is now read only.');
        }
    }

    public function discard(ActivityLifecycle $lifecycle): void
    {
        if ($this->attempt(fn () => $lifecycle->discardDraft($this->activity, $this->user()))) {
            session()->flash('notify', ['type' => 'success', 'message' => 'Draft deleted.']);
            $this->redirectRoute('activities.index', navigate: true);
        }
    }

    // ── Team (7.3) ─────────────────────────────────────────────────────

    public function addStaff(ActivityEditor $editor): void
    {
        $this->validate([
            'selectedStaff' => ['required', 'array', 'min:1'],
            'selectedStaff.*' => ['integer', 'exists:staff,id'],
            'rateScope' => ['required', 'in:local,international'],
            ...$this->internationalRules($this->rateScope === 'international'),
            ...$this->roleRules(),
            'reason' => [$this->activity->status->requiresAmendment() ? 'required' : 'nullable', 'string', 'max:1000'],
        ], $this->internationalMessages(), ['selectedStaff' => 'officers', 'reason' => 'reason for the change', 'roleOther' => 'role', ...self::INTL_ATTRIBUTES]);

        // A reason is kept only for people who overlap; the shared one fills any they left blank.
        $overlaps = app(ParticipantChecks::class)->conflictingStaff($this->activity->start_date, $this->activity->end_date, $this->activity->id);
        $reasons = collect($this->selectedStaff)->map(fn ($id) => (int) $id)->filter(fn ($id) => isset($overlaps[$id]))
            ->mapWithKeys(fn ($id) => [$id => trim((string) ($this->conflictReasons[$id] ?? '')) ?: trim($this->sameConflictReason)])->filter()->all();
        $result = $this->attempt(fn () => $editor->addStaff($this->activity, array_map('intval', $this->selectedStaff), ParticipantRole::from($this->role), $this->user(), $reasons, $this->reason ?: null, $this->roleOther, $this->internationalOrNull()));
        if (is_array($result)) {
            $this->done("{$result['added']} added.".($result['returned'] ? ' The change is beyond tolerance, so the activity is back with the CEO.' : ''), $result['warnings']);
        }
    }

    /**
     * Active staff matching the add-officers filters, not already on the team.
     *
     * @return Builder<Staff>
     */
    private function candidateQuery(bool $ignoreSelectedOnly = false)
    {
        $onTeam = $this->activity->participants()->whereNotNull('staff_id')->pluck('staff_id')->all();

        // Search first: nobody is listed until a name or PF number is typed, or a department or duty station is chosen.
        $browse = (bool) ($this->staffDepartment || $this->staffOffice || ($this->showSelectedOnly && ! $ignoreSelectedOnly));

        return app(StaffVisibility::class)->forPicker(Staff::query()->active(), $this->user(), $this->staffSearch, $browse)
            ->whereNotIn('id', $onTeam)
            ->when($this->staffDepartment, fn ($q, $id) => $id === 'none' ? $q->whereNull('department_id') : $q->where('department_id', $id))
            ->when($this->staffOffice, fn ($q, $id) => $q->where('office_id', $id))
            ->when($this->showSelectedOnly && ! $ignoreSelectedOnly, fn ($q) => $q->whereIn('id', array_map('intval', $this->selectedStaff) ?: [0]));
    }

    public function selectShown(): void
    {
        $this->selectedStaff = collect($this->selectedStaff)->map(fn ($id) => (int) $id)
            ->merge($this->candidateQuery()->pluck('id'))->unique()->values()->all();
    }

    public function clearShown(): void
    {
        $shown = $this->candidateQuery()->pluck('id')->all();
        $this->selectedStaff = collect($this->selectedStaff)->map(fn ($id) => (int) $id)->diff($shown)->values()->all();
        if ($this->selectedStaff === []) {
            $this->showSelectedOnly = false;
        }
    }

    /** Select everyone shown in one department, or clear them if they are all selected already. */
    public function toggleDepartment(string $departmentId): void
    {
        $ids = $this->candidateQuery()
            ->when($departmentId === 'none', fn ($q) => $q->whereNull('department_id'), fn ($q) => $q->where('department_id', (int) $departmentId))
            ->pluck('id');
        $selected = collect($this->selectedStaff)->map(fn ($id) => (int) $id);

        $this->selectedStaff = ($ids->diff($selected)->isEmpty() ? $selected->diff($ids) : $selected->merge($ids))->unique()->values()->all();
    }

    public function unselect(int $id): void
    {
        $this->selectedStaff = collect($this->selectedStaff)->map(fn ($s) => (int) $s)->reject(fn ($s) => $s === $id)->values()->all();
    }

    /** Add an external participant, or change one ($id). */
    public function openExternal(?int $id = null): void
    {
        $this->resetErrorBag();
        $this->reset([...self::EXTERNAL_FIELDS, 'role', 'roleOther', 'reason']);
        $this->externalStart = $this->activity->start_date->toDateString();
        $this->externalEnd = $this->activity->end_date->toDateString();
        if ($id) {
            $this->fillExternal($this->activity->participants()->where('is_external', true)->findOrFail($id));
        }
        $this->showAddExternal = true;
    }

    public function addExternal(ActivityEditor $editor): void
    {
        $this->validate([
            ...$this->externalRules(),
            'reason' => [$this->activity->status->requiresAmendment() ? 'required' : 'nullable', 'string', 'max:1000'],
        ], $this->externalMessages(), self::EXTERNAL_ATTRIBUTES + ['reason' => 'reason for the change']);

        $participant = $this->externalId ? $this->activity->participants()->where('is_external', true)->findOrFail($this->externalId) : null;
        $result = $this->attempt(fn () => $participant
            ? $editor->updateExternal($participant, $this->externalData(), ParticipantRole::from($this->role), $this->user(), $this->reason ?: null)
            : $editor->addExternal($this->activity, $this->externalData(), ParticipantRole::from($this->role), $this->user(), $this->reason ?: null));

        if ($result !== null) {
            $this->done($participant ? 'External participant updated.' : 'External participant added.');
        }
    }

    /** Officers added by number without their names, e.g. 10 Fund Account Managers. */
    public function addGroup(ActivityEditor $editor): void
    {
        $this->validate([
            'groupLabel' => ['required', 'string', 'max:255'],
            'groupCount' => ['required', 'integer', 'min:1', 'max:500'],
            'rateScope' => ['required', 'in:local,international'],
            'groupGrade' => $this->rateScope === 'international' ? ['nullable'] : ($this->groupGrade === ActivityParticipant::NO_PAY ? ['required'] : ['required', new DsaGrade(EmploymentType::Attachee)]),
            ...$this->internationalRules($this->rateScope === 'international'),
            ...$this->roleRules(),
            'reason' => [$this->activity->status->requiresAmendment() ? 'required' : 'nullable', 'string', 'max:1000'],
        ], $this->internationalMessages(), ['groupLabel' => 'who they are', 'groupCount' => 'number', 'groupGrade' => 'DSA scale', 'roleOther' => 'role', ...self::INTL_ATTRIBUTES]);

        if ($this->attempt(fn () => $editor->addGroup($this->activity, [
            'group_label' => $this->groupLabel,
            'headcount' => $this->groupCount,
            'job_grade' => $this->groupGrade,
            'international' => $this->internationalOrNull(),
            'role_other' => $this->roleOther,
        ], ParticipantRole::from($this->role), $this->user(), $this->reason ?: null))) {
            $this->done("{$this->groupCount} × {$this->groupLabel} added.");
        }
    }

    /** How an officer or a group is paid (local DSA scale or international): opens with what they have now. */
    public function openRate(int $id): void
    {
        $this->resetErrorBag();
        $this->resetInternational();
        $participant = $this->activity->participants()->where('is_external', false)->findOrFail($id);
        $this->rateId = $participant->id;
        $this->groupGrade = $participant->isGroup() ? (string) ($participant->job_grade ?: ($participant->isUnpaidGroup() ? ActivityParticipant::NO_PAY : '')) : '';
        if ($participant->isInternationalRate()) {
            $this->rateScope = 'international';
            $this->intlCurrency = (string) $participant->rate_currency;
            $this->intlForeign = (string) $participant->rate_foreign_amount;
            $this->intlLocal = (string) $participant->rate_amount;
            $this->intlUnit = $participant->rate_unit?->value ?? 'night';
        }
        $this->showRate = true;
    }

    public function saveRate(ActivityEditor $editor): void
    {
        $participant = $this->activity->participants()->where('is_external', false)->findOrFail($this->rateId);
        $this->validate([
            'rateScope' => ['required', 'in:local,international'],
            ...$this->internationalRules($this->rateScope === 'international'),
            'reason' => [$this->activity->status->requiresAmendment() ? 'required' : 'nullable', 'string', 'max:1000'],
        ], $this->internationalMessages(), [...self::INTL_ATTRIBUTES, 'reason' => 'reason for the change']);

        $result = $this->attempt(fn () => $editor->setParticipantRate($participant, $this->internationalOrNull(), $this->user(), $this->reason ?: null, $participant->isGroup() ? $this->groupGrade : null));
        if ($result !== null) {
            $this->done('The rate of '.$participant->displayName().' is saved. Their payment is worked out again.'.($result ? ' The change is beyond tolerance, so the activity is back with the CEO.' : ''));
        }
    }

    public function confirmRemoveParticipant(int $id): void
    {
        $this->participantId = $id;
        $this->showRemoveParticipant = true;
    }

    public function removeParticipant(ActivityEditor $editor): void
    {
        $participant = $this->activity->participants()->findOrFail($this->participantId);
        $this->validate(['reason' => [$this->activity->status->requiresAmendment() ? 'required' : 'nullable', 'string', 'max:1000']]);

        $returned = $this->attempt(fn () => $editor->removeParticipant($participant, $this->user(), $this->reason ?: null));
        if ($returned !== null) {
            $this->done('Removed from the team.'.($returned === true ? ' The change is beyond tolerance, so the activity is back with the CEO.' : ''));
        }
    }

    public function openDays(int $id): void
    {
        $participant = $this->activity->participants()->findOrFail($id);
        $this->resetErrorBag();
        $this->participantId = $id;
        $this->daysStart = $participant->startOn($this->activity)->toDateString();
        $this->daysEnd = $participant->endOn($this->activity)->toDateString();
        $this->reason = '';
        $this->overlapReason = '';
        $this->showDays = true;
    }

    public function saveDays(ActivityEditor $editor): void
    {
        $this->validate([
            'daysStart' => ['required', 'date', 'after_or_equal:'.$this->activity->start_date->toDateString(), 'before_or_equal:'.$this->activity->end_date->toDateString()],
            'daysEnd' => ['required', 'date', 'after_or_equal:daysStart', 'before_or_equal:'.$this->activity->end_date->toDateString()],
            'reason' => [$this->activity->status->requiresAmendment() ? 'required' : 'nullable', 'string', 'max:1000'],
        ], [
            'daysStart.after_or_equal' => 'The first day must be within the activity.',
            'daysStart.before_or_equal' => 'The first day must be within the activity.',
            'daysEnd.after_or_equal' => 'The last day cannot be before the first day.',
            'daysEnd.before_or_equal' => 'The last day must be within the activity, which ends '.$this->activity->end_date->format('d M Y').'.',
        ], ['daysStart' => 'first day', 'daysEnd' => 'last day', 'reason' => 'reason for the change']);

        $start = Carbon::parse($this->daysStart);
        $end = Carbon::parse($this->daysEnd);

        $participant = $this->activity->participants()->findOrFail($this->participantId);
        $returned = $this->attempt(fn () => $editor->setParticipantDates($participant, $start, $end, $this->user(), $this->reason ?: null, $this->overlapReason ?: null));

        if ($returned !== null) {
            $this->done($participant->displayName()."'s days updated.".($returned === true ? ' The cost change is beyond tolerance, so the activity is back with the CEO.' : ''));
        }
    }

    public function openExplain(int $id): void
    {
        $this->activity->participants()->findOrFail($id);
        $this->resetErrorBag();
        $this->participantId = $id;
        $this->overlapReason = '';
        $this->showExplain = true;
    }

    public function explainConflict(ActivityEditor $editor): void
    {
        $this->validate(['overlapReason' => ['required', 'string', 'max:500']], [], ['overlapReason' => 'reason']);

        $participant = $this->activity->participants()->findOrFail($this->participantId);
        if ($this->attempt(fn () => $editor->explainConflict($participant, $this->overlapReason, $this->user())) !== null) {
            $this->done('Reason recorded for '.$participant->displayName().'.');
        }
    }

    // ── Recall, release, reassignment ─────────────────────────────────

    public function openRelease(int $id): void
    {
        $participant = $this->activity->participants()->whereNotNull('staff_id')->findOrFail($id);
        $this->resetErrorBag();
        $this->reset(['releaseKind', 'releaseInitiatedBy', 'releaseReason', 'releaseDestination', 'releaseRevised', 'releaseRevisionReason', 'releaseExtraCategory', 'releaseExtraAmount', 'releaseExtraDescription']);
        $this->participantId = $id;
        $start = $participant->startOn($this->activity);
        $this->releaseLastDay = today()->between($start, $participant->endOn($this->activity)->copy()->subDay()) ? today()->toDateString() : $start->toDateString();
        $this->showRelease = true;
    }

    public function release(ParticipantReleases $releases): void
    {
        $this->validate([
            'releaseKind' => ['required', 'in:'.implode(',', array_keys(ParticipantRelease::KINDS))],
            'releaseLastDay' => ['required', 'date'],
            'releaseInitiatedBy' => ['required', 'string', 'max:255'],
            'releaseReason' => ['required', 'string', 'max:1000'],
            'releaseDestination' => [$this->releaseKind === ParticipantRelease::KIND_REASSIGNMENT ? 'required' : 'nullable', 'integer', 'exists:activities,id'],
            'releaseRevised.*' => ['nullable', 'regex:/^\d{1,3}(,?\d{3})*(\.\d{1,2})?$/'],
            'releaseRevisionReason' => ['nullable', 'string', 'max:1000'],
            'releaseExtraAmount' => ['nullable', 'regex:/^\d{1,3}(,?\d{3})*(\.\d{1,2})?$/'],
            'releaseExtraCategory' => [$this->releaseExtraAmount !== '' ? 'required' : 'nullable', 'exists:cost_categories,id'],
            'releaseExtraDescription' => ['nullable', 'string', 'max:255'],
        ], ['releaseRevised.*.regex' => 'Enter an amount such as 12,500.00.', 'releaseExtraAmount.regex' => 'Enter an amount such as 12,500.00.'],
            ['releaseLastDay' => 'last day', 'releaseInitiatedBy' => 'who asked for it', 'releaseReason' => 'reason', 'releaseDestination' => 'destination activity', 'releaseExtraCategory' => 'cost type']);

        $participant = $this->activity->participants()->findOrFail($this->participantId);
        $release = $this->attempt(fn () => $releases->release($participant, [
            'kind' => $this->releaseKind,
            'reason' => $this->releaseReason,
            'last_day' => Carbon::parse($this->releaseLastDay),
            'initiated_by_name' => $this->releaseInitiatedBy,
            'destination_activity_id' => $this->releaseDestination !== '' ? (int) $this->releaseDestination : null,
            'revised' => $this->releaseRevised,
            'revision_reason' => $this->releaseRevisionReason,
            'extra' => ['amount' => $this->releaseExtraAmount, 'cost_category_id' => $this->releaseExtraCategory !== '' ? (int) $this->releaseExtraCategory : null, 'description' => $this->releaseExtraDescription],
        ], $this->user()));

        if ($release instanceof ParticipantRelease) {
            $back = $this->activity->fresh()->status === ActivityStatus::AwaitingDecision;
            $this->done(sprintf('%s: %s. Available from %s.%s', $participant->displayName(), strtolower($release->kindLabel()), $release->availableFrom()->format('d M Y'),
                $back ? ' The cost rise is beyond tolerance, so the activity is back with the CEO.' : ''));
        }
    }

    public function setAttendance(int $id, string $status, ActivityEditor $editor): void
    {
        $participant = $this->activity->participants()->findOrFail($id);

        if ($this->attempt(fn () => $editor->recordAttendance($participant, ParticipationStatus::from($status), null, $this->user()))) {
            $this->done();
        }
    }

    public function setDaysAttended(int $id, $days, ActivityEditor $editor): void
    {
        $participant = $this->activity->participants()->findOrFail($id);
        $days = max(0, min(366, (int) $days));

        if ($this->attempt(fn () => $editor->recordAttendance($participant, ParticipationStatus::Attended, $days, $this->user()))) {
            $this->done();
        }
    }

    // ── Costs (7.4 / 7.8) ──────────────────────────────────────────────

    public function openCost(?int $id = null): void
    {
        $this->resetErrorBag();
        $this->reset(['costCategoryId', 'costParticipantId', 'costDescription', 'costTravelMode', 'costQueue']);
        $this->resetCostMethod();
        $this->costId = $id;
        if ($id && $line = $this->activity->costs()->find($id)) {
            $this->costCategoryId = (string) $line->cost_category_id;
            $this->costParticipantId = (string) ($line->activity_participant_id ?? '');
            $this->costDescription = (string) $line->description;
            $this->costTravelMode = (string) ($line->travel_mode?->value ?? '');
            $this->fillCostMethod($line);
        }
        $this->showCost = true;
    }

    /** The line in the cost popup, checked, as ActivityEditor::savePlannedCost() takes it (EntersCostLines). */
    protected function validatedCostLine(): ?array
    {
        $this->validate([
            // An external participant's allowance is worked out from their rate, never typed in.
            'costCategoryId' => ['required', Rule::exists('cost_categories', 'id')->where(fn ($q) => $q->where('code', '!=', DsaCalculator::EXTERNAL_CATEGORY_CODE))],
            'costParticipantId' => ['nullable', 'integer'],
            'costDescription' => ['nullable', 'string', 'max:255'],
            'costTravelMode' => ['nullable', 'in:'.implode(',', array_column(TravelMode::cases(), 'value'))],
            ...$this->costMethodRules(),
        ], ['costCategoryId.required' => 'Choose the cost type.'] + $this->costMethodMessages(), ['costCategoryId' => 'cost type'] + $this->costMethodAttributes());

        if ($this->costParticipantId && ! $this->activity->participants()->whereKey($this->costParticipantId)->exists()) {
            $this->addError('costParticipantId', 'Choose someone on this activity.');

            return null;
        }

        return [
            'cost_category_id' => (int) $this->costCategoryId,
            'activity_participant_id' => $this->costParticipantId ? (int) $this->costParticipantId : null,
            'description' => $this->costDescription ?: null,
            'travel_mode' => $this->costTravelMode ?: null,
        ] + $this->costMethodData();
    }

    /** Saves the line being edited, or every line added in the popup together (one reason covers them after submission). */
    public function saveCost(ActivityEditor $editor): void
    {
        $this->validate(['reason' => [$this->activity->status->requiresAmendment() ? 'required' : 'nullable', 'string', 'max:1000']]);

        $line = $this->costId ? $this->activity->costs()->findOrFail($this->costId) : null;
        $lines = $line ? array_filter([$this->validatedCostLine()]) : $this->costLinesToSave();
        if (! $lines) {
            return;
        }

        $returned = $this->attempt(fn () => $this->saveCostLines(array_values($lines), fn (array $data) => $editor->savePlannedCost($this->activity, $data, $this->user(), $line, $this->reason ?: null)));

        if ($returned !== null) {
            $message = count($lines) === 1 ? 'Planned cost saved.' : count($lines).' cost lines saved.';
            $this->done($message.(in_array(true, $returned, true) ? ' The increase is beyond tolerance, so the activity is back with the CEO.' : ''));
        }
    }

    public function removeCost(int $id, ActivityEditor $editor): void
    {
        $line = $this->activity->costs()->findOrFail($id);

        if ($this->activity->status->requiresAmendment()) {
            $this->costId = $id;
            $this->toast('Removing a planned cost after submission needs a reason: edit the line to 0 and give the reason instead.', 'warning');

            return;
        }

        if ($this->attempt(fn () => $editor->removePlannedCost($line, $this->user())) !== null) {
            $this->done('Cost line removed.');
        }
    }

    public function openOverride(int $id): void
    {
        $line = $this->activity->costs()->findOrFail($id);
        $this->costId = $id;
        $this->overrideAmount = (string) $line->estimated_amount;
        $this->showOverride = true;
    }

    public function saveOverride(DsaCalculator $dsa): void
    {
        abort_unless($this->user()->can('reference.manage'), 403); // CB-01: the Chief of Staff overrides
        $this->validate([
            'overrideAmount' => ['required', 'regex:/^\d{1,3}(,?\d{3})*(\.\d{1,2})?$/'],
            'reason' => ['required', 'string', 'max:500'],
        ], [], ['overrideAmount' => 'amount', 'reason' => 'justification']);

        $line = $this->activity->costs()->findOrFail($this->costId);
        if ($this->attempt(fn () => $dsa->override($line, $this->overrideAmount, $this->reason))) {
            $this->done('DSA overridden. The computed amount and your justification are kept.');
        }
    }

    public function recalculateDsa(DsaCalculator $dsa): void
    {
        abort_unless($this->user()->can('activities.manage'), 403);
        $warnings = $dsa->recalculate($this->activity);
        $this->done('DSA recalculated.', $warnings);
    }

    public function saveActual(int $id, ActivityEditor $editor): void
    {
        $line = $this->activity->costs()->findOrFail($id);
        $amount = trim((string) ($this->actuals[$id] ?? ''));

        if ($amount !== '' && ! preg_match('/^\d{1,3}(,?\d{3})*(\.\d{1,2})?$/', $amount)) {
            $this->addError("actuals.{$id}", 'Enter an amount such as 12,500.00.');

            return;
        }

        if ($this->attempt(fn () => $editor->recordActual($line, $amount === '' ? null : $amount, trim((string) ($this->financeRefs[$id] ?? '')) ?: null, $this->user()))) {
            $this->done('Actual recorded.');
        }
    }

    public function saveImprest(): void
    {
        abort_unless($this->user()->can('activities.execute'), 403);
        $this->validate([
            'imprestReference' => ['nullable', 'string', 'max:100'],
            'imprestStatus' => ['nullable', 'in:'.implode(',', array_column(ImprestStatus::cases(), 'value'))],
        ]);

        $this->activity->update(['imprest_reference' => $this->imprestReference ?: null, 'imprest_status' => $this->imprestStatus ?: null]);
        $this->done('Imprest details saved.');
    }

    // ── Locations, documents, directives ────────────────────────────────

    /** Every field required (EntersLocations). */
    public function addLocation(ActivityEditor $editor): void
    {
        $this->validate($this->locationRules(), $this->locationMessages(), $this->locationAttributes());

        if ($this->attempt(fn () => $editor->addLocation($this->activity, $this->locationData(), $this->user()))) {
            $this->done('Location added.');
        }
    }

    public function removeLocation(int $id, ActivityEditor $editor): void
    {
        $location = ActivityLocation::query()->where('activity_id', $this->activity->id)->findOrFail($id);

        if ($this->attempt(fn () => $editor->removeLocation($location, $this->user()))) {
            $this->done('Location removed.');
        }
    }

    public function uploadDocument(DocumentStore $store): void
    {
        abort_unless($this->user()->can('activities.manage'), 403);
        abort_if($this->activity->status->isReadOnly(), 403);
        $this->validate(['document' => ['required', 'file', 'mimes:pdf,doc,docx,xls,xlsx,jpg,jpeg,png', 'max:'.config('activities.max_document_kb')]]);

        $kind = $this->activity->documents()->where('kind', ActivityDocument::KIND_MEMO)->exists() ? ActivityDocument::KIND_OTHER : ActivityDocument::KIND_MEMO;
        $store->store($this->activity, $this->document, $kind, $this->user());
        $this->done($kind === ActivityDocument::KIND_MEMO ? 'Source document attached.' : 'Document attached.');
    }

    public function saveDirective(): void
    {
        abort_unless($this->user()->can('directives.manage'), 403);
        $this->validate([
            'directiveBody' => ['required', 'string', 'max:2000'],
            'directiveDepartment' => ['nullable', 'exists:departments,id'],
            'directiveDue' => ['nullable', 'date'],
        ], [], ['directiveBody' => 'directive']);

        Directive::create([
            'activity_id' => $this->activity->id,
            'body' => $this->directiveBody,
            'responsible_department_id' => $this->directiveDepartment ?: null,
            'due_on' => $this->directiveDue ?: null,
            'status' => Directive::STATUS_OPEN,
            'on_ceo_instruction' => ! $this->user()->can('activities.decide'),
            'issued_by' => $this->user()->id,
        ]);
        $this->done('Directive recorded.');
    }

    public function render(ActivityCosting $costing, ParticipantChecks $checks, BudgetPosition $budget, ParticipantReleases $releases): View
    {
        $activity = $this->activity->load([
            'category', 'type', 'organisingDepartment', 'budgetLine', 'locations.region', 'locations.county', 'locations.constituency',
            'participants.staff.department', 'participants.designation', 'participants.department', 'costs.category', 'costs.participant.staff',
            'documents', 'decisions.recorder', 'decisions.document', 'directives.department', 'report.document', 'report.recorder', 'report.reviewer',
            'statusHistory.user', 'amendments.user', 'approver', 'creator', 'submissionLink', 'reviewNotes.user', 'responsibleHod',
            'instructions.department', 'instructions.completer',
            'participants.releases.recorder', 'participants.releases.destination',
        ]);

        // The cost effect of a release, worked out as the form is filled in, before it is confirmed.
        $releasing = $this->showRelease && $this->participantId ? $activity->participants->firstWhere('id', $this->participantId) : null;
        $releasePreview = null;
        $releaseError = null;
        if ($releasing && $this->releaseLastDay) {
            try {
                $releasePreview = $releases->preview($releasing, Carbon::parse($this->releaseLastDay),
                    collect($this->releaseRevised)->filter(fn ($v) => preg_match('/^\d{1,3}(,?\d{3})*(\.\d{1,2})?$/', (string) $v))->all(),
                    preg_match('/^\d{1,3}(,?\d{3})*(\.\d{1,2})?$/', $this->releaseExtraAmount) ? ['amount' => $this->releaseExtraAmount, 'cost_category_id' => (int) $this->releaseExtraCategory, 'description' => $this->releaseExtraDescription] : []);
            } catch (ActivityWorkflowException $e) {
                $releaseError = $e->getMessage();
            }
        }

        $conflicts = $checks->conflictsFor($activity);
        $fieldDays = $activity->participants->where('is_external', false)->whereNotNull('staff_id')
            ->mapWithKeys(fn (ActivityParticipant $p) => [$p->id => $checks->fieldDayFlags($p->staff_id, $activity, $p->plannedDays($activity))]);

        // The days popup warns as soon as the chosen days overlap another approved activity.
        $daysOverlap = collect();
        $daysParticipant = $this->showDays && $this->participantId ? $activity->participants->firstWhere('id', $this->participantId) : null;
        if ($daysParticipant?->staff_id && $this->daysStart && $this->daysEnd && $this->daysEnd >= $this->daysStart) {
            $daysOverlap = $checks->conflicts($daysParticipant->staff_id, Carbon::parse($this->daysStart), Carbon::parse($this->daysEnd), $activity->id);
        }

        $candidates = collect();
        $picker = [];
        if ($this->showAddStaff) {
            $overlaps = $checks->conflictingStaff($activity->start_date, $activity->end_date, $activity->id);
            $selected = array_map('intval', $this->selectedStaff);
            $fy = FinancialYear::for($activity->start_date);
            $yearDays = $checks->plannedFieldDaysByStaff($fy->start(), $fy->end(), $activity->id);

            $candidates = $this->candidateQuery()->with(['department', 'designation'])->orderBy('name')->limit(500)->get()
                ->map(fn (Staff $s) => ['staff' => $s, 'conflicts' => collect($overlaps[$s->id] ?? []), 'yearDays' => $yearDays[$s->id] ?? 0]);
            if ($this->staffSort === 'fewest') {
                $candidates = $candidates->sortBy([['yearDays', 'asc'], [fn ($a, $b) => strcmp($a['staff']->name, $b['staff']->name)]])->values();
            }

            $picker = [
                'groups' => $candidates->groupBy(fn ($c) => $c['staff']->department_id ?? 'none')
                    ->map(fn ($rows, $key) => [
                        'key' => (string) $key,
                        'name' => $rows->first()['staff']->department?->name ?? 'No department',
                        'rows' => $rows,
                        'selected' => $rows->filter(fn ($c) => in_array($c['staff']->id, $selected, true))->count(),
                    ])->sortBy('name')->values(),
                'shownSelected' => $candidates->filter(fn ($c) => in_array($c['staff']->id, $selected, true))->count(),
                'available' => $this->candidateQuery(true)->count(),
                'selectedStaff' => Staff::query()->whereIn('id', $selected)->orderBy('name')->get(['id', 'name', 'department_id']),
                'selectedWithOverlap' => collect($selected)->filter(fn ($id) => isset($overlaps[$id]))->count(),
                'departments' => Department::query()->active()->ordered()->get(['id', 'name']),
                'offices' => Office::query()->active()->ordered()->get(['id', 'name']),
                'yearLabel' => $fy->label(),
                'yearLimit' => app(AppSettings::class)->int('field_days_threshold_year'),
            ];
        }

        return view('livewire.activities.show', [
            'breakdown' => $costing->breakdown($activity),
            'byCategory' => $costing->byCategory($activity),
            'conflicts' => $conflicts,
            'fieldDays' => $fieldDays,
            'daysOverlap' => $daysOverlap,
            'explaining' => $this->showExplain && $this->participantId ? $activity->participants->firstWhere('id', $this->participantId) : null,
            'candidates' => $candidates,
            'picker' => $picker,
            'costCategories' => CostCategory::query()->active()->where('code', '!=', DsaCalculator::EXTERNAL_CATEGORY_CODE)->ordered()->get(),
            'grades' => DsaRate::grades(),
            'rateUnits' => RateUnit::cases(),
            'dsaUnit' => RateUnit::forDsaBasis((string) app(AppSettings::class)->get('dsa_basis')),
            'reservedForCeo' => $activity->isReservedForCeo() && ! $this->user()->can('activities.decide'),
            'departments' => Department::query()->active()->ordered()->get(['id', 'name']),
            'regions' => Region::query()->orderBy('name')->get(['id', 'name']),
            'counties' => County::query()->orderBy('name')->get(['id', 'name']),
            'constituencies' => $this->locCounty ? Constituency::query()->where('county_id', $this->locCounty)->orderBy('name')->get(['id', 'name']) : collect(),
            'removing' => $this->participantId ? $activity->participants->firstWhere('id', $this->participantId) : null,
            'overriding' => $this->costId ? $activity->costs->firstWhere('id', $this->costId) : null,
            'user' => $this->user(),
            'forwardsToChiefOfStaff' => ReviewOffice::forUser($this->user()) === ReviewOffice::AssistantChiefOfStaff && app(AppSettings::class)->bool('acos_forwards_via_cos'),
            'withChiefOfStaffOnly' => $activity->status === ActivityStatus::UnderReview && $activity->review_office === ReviewOffice::ChiefOfStaff && ReviewOffice::forUser($this->user()) === ReviewOffice::AssistantChiefOfStaff,
            'recommendationOptions' => ReviewRecommendation::cases(),
            'budget' => $budget->forActivity($activity),
            'canRelease' => ParticipantReleases::canRelease($activity) && $this->user()->can('activities.execute'),
            'releasing' => $releasing,
            'releasePreview' => $releasePreview,
            'releaseError' => $releaseError,
            'releaseKinds' => ParticipantRelease::KINDS,
            'destinations' => $releasing ? Activity::query()->whereKeyNot($activity->id)
                ->status(ActivityStatus::Draft, ActivityStatus::UnderReview, ActivityStatus::AwaitingDecision, ActivityStatus::Returned, ActivityStatus::Approved, ActivityStatus::InProgress)
                ->whereDate('end_date', '>=', $this->releaseLastDay ?: today())->orderBy('start_date')->limit(200)->get(['id', 'reference', 'title', 'start_date', 'end_date']) : collect(),
        ])->title($activity->reference.' · '.$activity->title);
    }
}
