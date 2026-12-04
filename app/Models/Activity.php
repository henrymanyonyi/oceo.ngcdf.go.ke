<?php

namespace App\Models;

use App\Enums\ActivityStatus;
use App\Enums\DecisionMode;
use App\Enums\ImprestStatus;
use App\Enums\PreparationCapacity;
use App\Enums\Rag;
use App\Enums\ReviewOffice;
use App\Enums\SubmissionRoute;
use App\Models\Concerns\Auditable;
use App\Support\FinancialYear;
use App\Support\Money;
use App\Support\WorkingDays;
use Database\Factories\ActivityFactory;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * One field activity (FRD 11, "Activity"). Status changes go through
 * App\Services\ActivityLifecycle; totals are maintained by
 * App\Services\ActivityCosting — do not write either directly.
 *
 * Soft deletes exist only so a Draft can be discarded (CF-10); every other
 * activity is cancelled, never deleted.
 */
class Activity extends Model
{
    use Auditable;

    /** @use HasFactory<ActivityFactory> */
    use HasFactory;

    use SoftDeletes;

    /** The memo's formatted sections (App\Support\RichText): cleaned wherever they are saved (ActivityEditor). */
    public const RICH_FIELDS = ['purpose', 'expected_outputs', 'justification', 'risks', 'approval_request'];

    protected $fillable = [
        'reference',
        'title',
        'purpose',
        'expected_outputs',
        'justification',
        'risks',
        'memo_sections',
        'requested_budget',
        'responsible_hod_id',
        'responsible_hod_name',
        'notes',
        'approval_request',
        'activity_category_id',
        'category_other',
        'activity_type_id',
        'programme_id',
        'budget_line_id',
        'organising_department_id',
        'target_audience',
        'memo_from',
        'memo_prepared_by',
        'source_reference',
        'own_reference',
        'source_received_on',
        'issued_on',
        'start_date',
        'end_date',
        'days',
        'nights',
        'count_externals_in_per_head',
        'imprest_reference',
        'imprest_status',
        'submission_link_id',
        'prepared_by_staff_id',
        'submitted_by_name',
        'submitted_by_email',
        'submitted_by_phone',
        'submitted_at',
        'created_by',
    ];

    // status, review_office, decision/approval fields, execution timestamps, flags and the
    // stored totals are deliberately not fillable: only ActivityLifecycle and
    // ActivityCosting write them.

    protected $attributes = [
        'status' => 'draft',
    ];

    protected function casts(): array
    {
        return [
            'status' => ActivityStatus::class,
            'approval_mode' => DecisionMode::class,
            'review_office' => ReviewOffice::class,
            'submission_route' => SubmissionRoute::class,
            'imprest_status' => ImprestStatus::class,
            'start_date' => 'date',
            'end_date' => 'date',
            'source_received_on' => 'date',
            'issued_on' => 'date',
            'hod_acting' => 'boolean',
            'preparation_capacity' => PreparationCapacity::class,
            'officer_signs' => 'boolean',
            'actual_start_date' => 'date',
            'actual_end_date' => 'date',
            'report_due_on' => 'date',
            'approved_at' => 'datetime',
            'memo_numbered_at' => 'datetime',
            'own_reference' => 'boolean',
            'compliance_override_at' => 'datetime',
            'submitted_at' => 'datetime',
            'commenced_at' => 'datetime',
            'completed_at' => 'datetime',
            'closed_at' => 'datetime',
            'count_externals_in_per_head' => 'boolean',
            'actuals_complete' => 'boolean',
            'is_late_notice' => 'boolean',
            'is_retrospective' => 'boolean',
            'estimated_total' => 'decimal:2',
            'actual_total' => 'decimal:2',
            'cost_total' => 'decimal:2',
            'requested_budget' => 'decimal:2',
            'memo_sections' => 'array',
        ];
    }

    protected static function booted(): void
    {
        // Reference is derived from the id, so it is unique without a sequence table.
        static::created(function (Activity $activity): void {
            $activity->reference = sprintf('FAPM-%s-%05d', FinancialYear::for($activity->start_date ?? today())->shortLabel(), $activity->id);
            $activity->saveQuietly();
        });
    }

    /** A Regional Coordinator's memo: the region it comes from (null for a department's memo). @return BelongsTo<Region, $this> */
    public function originatingRegion(): BelongsTo
    {
        return $this->belongsTo(Region::class, 'originating_region_id');
    }

    public function isRegional(): bool
    {
        return $this->originating_region_id !== null;
    }

    /**
     * Memos of the same originating unit as this one: the same region for a regional memo, otherwise the
     * same department's own memos (a region's memos are never counted as its coordinator's department's).
     *
     * @param  Builder<static>  $query
     */
    public function scopeSameUnitAs(Builder $query, Activity $memo): void
    {
        $memo->originating_region_id
            ? $query->where('originating_region_id', $memo->originating_region_id)
            : $query->where('organising_department_id', $memo->organising_department_id ?? 0)->whereNull('originating_region_id');
    }

    /** @return BelongsTo<ActivityCategory, $this> */
    public function category(): BelongsTo
    {
        return $this->belongsTo(ActivityCategory::class, 'activity_category_id');
    }

    /** The category as shown: the words typed in for "Other (specify)". */
    public function categoryLabel(): string
    {
        $name = (string) $this->category?->name;

        return $this->category?->requires_detail && filled($this->category_other) ? $name.': '.$this->category_other : $name;
    }

    /**
     * How the Head of Department sent the memo on. Memos submitted before the choice existed,
     * and those the Office of the CEO forwards, follow the review route.
     */
    public function route(): SubmissionRoute
    {
        return $this->submission_route ?? SubmissionRoute::Review;
    }

    /** Sent by the Head of Department directly to the CEO: the Chief of Staff and the Assistant take no part. */
    public function isDirectToCeo(): bool
    {
        return $this->submission_route === SubmissionRoute::Direct;
    }

    /**
     * A memo sent directly to the CEO and not yet decided (with the CEO, or returned by the CEO to the
     * Head of Department). Only the CEO acts on it for the Office of the CEO; the Chief of Staff and the
     * Assistant may read it but not review, comment, edit, record a decision, postpone or cancel it.
     */
    public function isReservedForCeo(): bool
    {
        return $this->isDirectToCeo() && in_array($this->status, [ActivityStatus::AwaitingDecision, ActivityStatus::ReturnedToHod], true);
    }

    /** @return BelongsTo<ActivityType, $this> */
    public function type(): BelongsTo
    {
        return $this->belongsTo(ActivityType::class, 'activity_type_id');
    }

    /** @return BelongsTo<Programme, $this> */
    public function programme(): BelongsTo
    {
        return $this->belongsTo(Programme::class);
    }

    /** @return BelongsTo<BudgetLine, $this> */
    public function budgetLine(): BelongsTo
    {
        return $this->belongsTo(BudgetLine::class);
    }

    /**
     * The requesting department (FRD PL-01).
     *
     * @return BelongsTo<Department, $this>
     */
    public function organisingDepartment(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'organising_department_id');
    }

    /** @return BelongsTo<SubmissionLink, $this> */
    public function submissionLink(): BelongsTo
    {
        return $this->belongsTo(SubmissionLink::class);
    }

    /** @return BelongsTo<User, $this> */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /** @return BelongsTo<User, $this> */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** @return BelongsToMany<Tag, $this> */
    public function tags(): BelongsToMany
    {
        return $this->belongsToMany(Tag::class)->orderBy('name');
    }

    /** @return HasMany<ActivityLocation, $this> */
    public function locations(): HasMany
    {
        return $this->hasMany(ActivityLocation::class)->orderBy('id');
    }

    /** @return HasMany<ActivityParticipant, $this> */
    public function participants(): HasMany
    {
        return $this->hasMany(ActivityParticipant::class);
    }

    /** @return HasMany<ActivityCost, $this> */
    public function costs(): HasMany
    {
        return $this->hasMany(ActivityCost::class);
    }

    /** @return HasMany<ActivityDocument, $this> */
    public function documents(): HasMany
    {
        return $this->hasMany(ActivityDocument::class)->latest();
    }

    /** @return HasMany<ActivityStatusHistory, $this> */
    public function statusHistory(): HasMany
    {
        return $this->hasMany(ActivityStatusHistory::class)->orderBy('id');
    }

    /** @return HasMany<CeoDecision, $this> */
    public function decisions(): HasMany
    {
        return $this->hasMany(CeoDecision::class)->orderBy('id');
    }

    /** @return HasOne<CeoDecision, $this> */
    public function latestDecision(): HasOne
    {
        return $this->hasOne(CeoDecision::class)->latestOfMany();
    }

    /**
     * The CEO's instructions to Finance and Procurement (App\Services\ActionInstructions).
     *
     * @return HasMany<ActionInstruction, $this>
     */
    public function instructions(): HasMany
    {
        return $this->hasMany(ActionInstruction::class);
    }

    /** @return HasMany<Directive, $this> */
    public function directives(): HasMany
    {
        return $this->hasMany(Directive::class)->latest();
    }

    /** @return HasOne<ReportReceipt, $this> */
    public function report(): HasOne
    {
        return $this->hasOne(ReportReceipt::class);
    }

    /** @return HasMany<ActivityAmendment, $this> */
    public function amendments(): HasMany
    {
        return $this->hasMany(ActivityAmendment::class)->latest('id');
    }

    /**
     * The Head of Department responsible for the memo. created_by is who
     * actually prepared it, which differs when the Office of the CEO records
     * it on the Head of Department's behalf.
     *
     * @return BelongsTo<User, $this>
     */
    public function responsibleHod(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsible_hod_id');
    }

    /** @return HasMany<ParticipantRelease, $this> */
    public function releases(): HasMany
    {
        return $this->hasMany(ParticipantRelease::class)->orderBy('id');
    }

    /**
     * Prepared in the system by the responsible Head of Department, so the
     * memo the system generates stands as the memo (no signed upload needed).
     */
    /** @return BelongsTo<Staff, $this> */
    public function preparedBy(): BelongsTo
    {
        return $this->belongsTo(Staff::class, 'prepared_by_staff_id')->withTrashed();
    }

    /** Prepared by an officer through a Head of Department's delegated link (App\Services\DelegatedMemos). */
    public function isDelegated(): bool
    {
        return $this->prepared_by_staff_id !== null;
    }

    /** The officer who prepares it has it: being written, or returned to them. The Head does not edit it meanwhile. */
    public function isWithPreparer(): bool
    {
        return $this->isDelegated() && in_array($this->status, [ActivityStatus::Draft, ActivityStatus::ReturnedToPreparer], true);
    }

    /** The Head of Department's designation as signed on the memo, with "Ag." when they signed as acting. */
    public function signedDesignation(): ?string
    {
        return $this->hod_designation ? ($this->hod_acting ? 'Ag. ' : '').$this->hod_designation : null;
    }

    /** Declined by the Head of Department before it ever reached the Office of the CEO. */
    public function wasDeclinedByHod(): bool
    {
        return $this->status === ActivityStatus::Declined && $this->statusHistory()
            ->where('from_status', ActivityStatus::WithHod->value)->where('to_status', ActivityStatus::Declined->value)->exists();
    }

    public function isDepartmentOriginated(): bool
    {
        return $this->responsible_hod_id !== null && (int) $this->responsible_hod_id === (int) $this->created_by;
    }

    /** @return HasMany<ActivityReviewNote, $this> */
    /**
     * The status change that last sent the memo back (to the Head, the preparer or by the CEO), or null if it never was.
     * Needs statusHistory.
     */
    public function lastReturn(): ?ActivityStatusHistory
    {
        return $this->statusHistory
            ->filter(fn (ActivityStatusHistory $h) => in_array($h->to_status, [ActivityStatus::Returned, ActivityStatus::ReturnedToHod, ActivityStatus::ReturnedToPreparer], true))
            ->last();
    }

    /**
     * Review notes written since the memo was last returned, newest first (4 Dec 2026). A recommendation given before
     * a return belongs to the version that was returned, so it is never shown as the current one. Needs reviewNotes and statusHistory.
     *
     * @return Collection<int, ActivityReviewNote>
     */
    public function currentReviewNotes(): Collection
    {
        $return = $this->lastReturn();

        return $return ? $this->reviewNotes->filter(fn (ActivityReviewNote $n) => $n->created_at->gt($return->created_at))->values() : $this->reviewNotes->values();
    }

    /**
     * Other live memos of the same department for the same activity: the same title on the same dates (4 Dec 2026).
     * A Head who starts a second memo instead of correcting the first leaves two in the system, one of which can sit
     * with the CEO while the other is returned.
     *
     * @return Collection<int, Activity>
     */
    public function possibleDuplicates(): Collection
    {
        return static::query()
            ->where('id', '!=', $this->id)
            ->where('organising_department_id', $this->organising_department_id)
            ->whereDate('start_date', $this->start_date)
            ->whereDate('end_date', $this->end_date)
            ->whereRaw('LOWER(TRIM(title)) = ?', [mb_strtolower(trim((string) $this->title))])
            ->whereNotIn('status', [ActivityStatus::Cancelled, ActivityStatus::Declined])
            ->get();
    }

    public function reviewNotes(): HasMany
    {
        return $this->hasMany(ActivityReviewNote::class)->latest('id');
    }

    public function responsibleHodLabel(): ?string
    {
        return $this->responsible_hod_name ?: $this->responsibleHod?->name;
    }

    /** Prepared by someone other than the responsible Head of Department. */
    public function isPreparedOnBehalf(): bool
    {
        return $this->responsibleHodLabel() !== null && ($this->responsible_hod_id === null || (int) $this->responsible_hod_id !== (int) $this->created_by);
    }

    /** A draft the Head of Department is still preparing (not one the Office of the CEO is recording). */
    public function isDepartmentDraft(): bool
    {
        return $this->status === ActivityStatus::Draft && $this->isDepartmentOriginated();
    }

    /** Who holds the memo now. */
    public function currentHolder(): string
    {
        $department = $this->organisingDepartment?->name;

        return match ($this->status) {
            ActivityStatus::Draft => $this->isWithPreparer() ? ($this->submitted_by_name ?: 'The officer preparing it') : ($this->isDepartmentDraft() ? 'Head of Department'.($department ? ", {$department}" : '') : 'Office of the CEO'),
            ActivityStatus::ReturnedToPreparer => $this->submitted_by_name ?: 'The officer preparing it',
            ActivityStatus::WithHod => 'Head of Department'.($department ? ", {$department}" : ''),
            ActivityStatus::ReturnedToHod => 'Head of Department'.($department ? ", {$department}" : ''),
            ActivityStatus::UnderReview => $this->review_office?->label() ?? 'Office of the CEO',
            ActivityStatus::AwaitingDecision => 'Chief Executive Officer',
            ActivityStatus::Returned => 'Chief of Staff and Assistant Chief of Staff',
            ActivityStatus::Declined => $this->wasDeclinedByHod() ? 'Nobody: the Head of Department declined it' : 'Nobody: the CEO declined it',
            default => 'Nobody: the CEO has decided',
        };
    }

    /** What has to happen next, in plain words. */
    public function nextAction(): string
    {
        return match ($this->status) {
            ActivityStatus::Draft => match (true) {
                $this->isWithPreparer() => 'The officer completes the memo and submits it to the Head of Department.',
                $this->isDepartmentDraft() => 'Complete the memo and submit it for review.',
                default => 'Complete the memo and forward it to the CEO.',
            },
            ActivityStatus::WithHod => 'The Head of Department forwards it (through the COS/ACOS office or directly to the CEO), returns it to the officer or declines it.',
            ActivityStatus::ReturnedToPreparer => 'The officer makes the changes asked for and submits it again.',
            ActivityStatus::UnderReview => 'Review the memo, then forward it or return it for correction.',
            ActivityStatus::ReturnedToHod => $this->isDirectToCeo() ? 'Make the corrections the CEO asked for and resubmit it to the CEO.' : 'Make the corrections asked for and resubmit.',
            ActivityStatus::AwaitingDecision => 'The CEO approves and authorises, declines, or returns it.',
            ActivityStatus::Returned => 'Answer the CEO\'s comments, then forward it again or return it to the Head of Department.',
            ActivityStatus::Declined => $this->wasDeclinedByHod() ? 'None. The Head of Department declined this memo.' : 'None. The CEO declined this memo.',
            ActivityStatus::Cancelled => 'None. The activity was cancelled.',
            default => 'None. Approved and authorised'.($this->approved_at ? ' on '.$this->approved_at->format('d M Y') : '').'.',
        };
    }

    /**
     * The most recent comment that matters to the reader: a review note, or a
     * reason given when the memo was returned, forwarded or decided.
     *
     * @return array{body: string, by: string, at: Carbon}|null
     */
    public function latestComment(): ?array
    {
        $note = $this->reviewNotes->first();
        $history = $this->statusHistory->filter(fn (ActivityStatusHistory $h) => filled($h->reason) && $h->user_id !== null)->sortByDesc('id')->first();

        $candidates = collect([
            $note ? ['body' => $note->body, 'by' => $note->user?->name ?? 'Unknown', 'at' => $note->created_at] : null,
            $history ? ['body' => $history->reason, 'by' => $history->actorLabel(), 'at' => $history->created_at] : null,
        ])->filter();

        return $candidates->sortByDesc(fn (array $c) => $c['at']->getTimestamp())->first();
    }

    public function locationSummary(): string
    {
        return $this->locations->map(fn (ActivityLocation $l) => $l->label())->filter()->implode('; ');
    }

    public function headcount(): int
    {
        return $this->staff_count + ($this->count_externals_in_per_head ? $this->external_count : 0);
    }

    /** Best-known cost (actual where entered, planned otherwise) per counted head, in cents. */
    public function costPerHead(): ?int
    {
        $heads = $this->headcount();

        return $heads > 0 ? Money::divide(Money::toCents($this->cost_total), $heads) : null;
    }

    /** The memo's REF NO: the number given on first submission, else the external memo's own number (older memos). */
    public function memoReference(): ?string
    {
        return $this->memo_number ?: ($this->source_reference ?: null);
    }

    /** Completed, past the report due date, and the department's report is not in (none yet, or returned for correction). */
    public function isReportOverdue(): bool
    {
        if ($this->status !== ActivityStatus::Completed || ! $this->report_due_on?->isBefore(today())) {
            return false;
        }
        $report = $this->reportReceipt();

        return ! $report || $report->isReturned();
    }

    /** The report, loaded if a list did not load it (lists call rag() on every row). */
    private function reportReceipt(): ?ReportReceipt
    {
        return $this->relationLoaded('report') ? $this->report : $this->report()->first();
    }

    /**
     * Whether the activity report reached the CEO within the due period
     * (Settings › Thresholds, working days after the end date). Timed from
     * the date it was first received.
     *
     * @return array{status: 'on_time'|'late'|'due'|'overdue', days: int, received_on: ?Carbon, due_on: Carbon}|null
     */
    public function reportTimeliness(): ?array
    {
        if (! $this->report_due_on) {
            return null;
        }

        $received = $this->reportReceipt()?->received_on;
        if ($received) {
            $late = WorkingDays::between($this->report_due_on, $received);

            return ['status' => $late > 0 ? 'late' : 'on_time', 'days' => $late, 'received_on' => $received, 'due_on' => $this->report_due_on];
        }

        $late = WorkingDays::between($this->report_due_on, today());

        return $late > 0
            ? ['status' => 'overdue', 'days' => $late, 'received_on' => null, 'due_on' => $this->report_due_on]
            : ['status' => 'due', 'days' => WorkingDays::between(today(), $this->report_due_on), 'received_on' => null, 'due_on' => $this->report_due_on];
    }

    /** "Submitted on time", "Submitted 2 working days late", "Due in 3 working days", "Overdue by 4 working days". */
    public function reportTimelinessLabel(): ?string
    {
        $t = $this->reportTimeliness();
        $days = fn (int $n) => $n.' working '.($n === 1 ? 'day' : 'days');

        return match ($t['status'] ?? null) {
            'on_time' => 'Submitted on time',
            'late' => 'Submitted '.$days($t['days']).' late',
            'overdue' => 'Overdue by '.$days($t['days']),
            'due' => $t['days'] === 0 ? 'Due today' : 'Due in '.$days($t['days']),
            default => null,
        };
    }

    /**
     * FRD EX-01: an approved activity whose start date has come and whose
     * commencement is not yet confirmed is amber after its first day, red after two.
     */
    public function commencementRag(): ?Rag
    {
        if ($this->status !== ActivityStatus::Approved || $this->start_date->isAfter(today())) {
            return null;
        }

        $daysLate = (int) $this->start_date->diffInDays(today());

        return match (true) {
            $daysLate >= 2 => Rag::Red,
            $daysLate >= 1 => Rag::Amber,
            default => Rag::Green,
        };
    }

    /** Overall RAG indicator for lists and dashboards (DB-06). */
    public function rag(): ?Rag
    {
        if ($rag = $this->commencementRag()) {
            return $rag;
        }

        if ($this->status === ActivityStatus::Completed && $this->report_due_on) {
            return $this->isReportOverdue() ? Rag::Red : Rag::Amber;
        }

        if ($this->status === ActivityStatus::InProgress && $this->end_date->isBefore(today())) {
            return Rag::Amber;
        }

        return in_array($this->status, [ActivityStatus::Approved, ActivityStatus::InProgress, ActivityStatus::ReportReceived, ActivityStatus::Closed], true)
            ? Rag::Green
            : null;
    }

    /**
     * @param  Builder<static>  $query
     */
    public function scopeStatus(Builder $query, ActivityStatus ...$statuses): void
    {
        $query->whereIn('status', ActivityStatus::values(...$statuses));
    }

    /**
     * The memos a user may see: everything for the Office of the CEO, only
     * their own department's for a Head of Department, nothing otherwise.
     *
     * @param  Builder<static>  $query
     */
    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if ($user->can('activities.view')) {
            return;
        }

        if ($user->can('memos.originate') && $user->isRegionalCoordinator()) {
            $query->where('originating_region_id', $user->region_id ?? 0);

            return;
        }

        if ($user->can('memos.originate') && $user->department_id) {
            $query->where('organising_department_id', $user->department_id)->whereNull('originating_region_id');

            return;
        }

        $query->whereRaw('1 = 0');
    }

    /**
     * Read only, and only once approved: the Head of a department the CEO has instructed to act on this
     * activity (Finance, Procurement or any other) may read the approved memo (26 October 2026). Never
     * its budget position, and never any action; isVisibleTo() still decides who may change it.
     */
    public function isReadableByInstructedHead(User $user): bool
    {
        return $this->status->isApprovedOrLater()
            && $user->can('instructions.action') && isset($user->department_id)
            && $this->instructions()->where('department_id', $user->department_id)->exists();
    }

    /** May read this memo: anyone it is visible to, or an instructed Head once it is approved. */
    public function isReadableBy(User $user): bool
    {
        return $this->isVisibleTo($user) || $this->isReadableByInstructedHead($user);
    }

    /** The Office of the CEO; a Regional Coordinator for their region's memos; a Head for their department's own (not its regions'). */
    public function isVisibleTo(User $user): bool
    {
        if ($user->can('activities.view')) {
            return true;
        }
        if (! $user->can('memos.originate')) {
            return false;
        }
        if ($user->isRegionalCoordinator()) {
            return $user->region_id !== null && (int) $this->originating_region_id === (int) $user->region_id;
        }

        return $user->department_id !== null && $this->originating_region_id === null && (int) $this->organising_department_id === (int) $user->department_id;
    }

    /**
     * Title, reference, source memo, or a participant's name (SR-01).
     *
     * @param  Builder<static>  $query
     */
    public function scopeSearch(Builder $query, ?string $term): void
    {
        $term = trim((string) $term);
        if ($term === '') {
            return;
        }

        $query->where(fn (Builder $q) => $q
            ->where('title', 'like', "%{$term}%")
            ->orWhere('reference', 'like', "%{$term}%")
            ->orWhere('source_reference', 'like', "%{$term}%")
            ->orWhere('memo_number', 'like', "%{$term}%")
            ->orWhereHas('participants', fn (Builder $p) => $p
                ->where('external_name', 'like', "%{$term}%")
                ->orWhereHas('staff', fn (Builder $s) => $s->where('name', 'like', "%{$term}%"))));
    }

    /**
     * Activities whose dates overlap the given range (inclusive).
     *
     * @param  Builder<static>  $query
     */
    public function scopeOverlapping(Builder $query, $start, $end): void
    {
        $query->whereDate('start_date', '<=', $end)->whereDate('end_date', '>=', $start);
    }
}
