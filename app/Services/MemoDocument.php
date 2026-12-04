<?php

namespace App\Services;

use App\Enums\ActivityStatus;
use App\Enums\CostMethod;
use App\Enums\DecisionMode;
use App\Enums\PreparationCapacity;
use App\Enums\RateUnit;
use App\Enums\SigningAction;
use App\Models\Activity;
use App\Models\ActivityCost;
use App\Models\ActivityParticipant;
use App\Models\ActivityStatusHistory;
use App\Models\DsaRate;
use App\Models\User;
use App\Support\Currency;
use App\Support\DocumentFont;
use App\Support\DsaPeriod;
use App\Support\FileName;
use App\Support\Money;
use App\Support\RichText;
use Barryvdh\DomPDF\Facade\Pdf;
use Barryvdh\DomPDF\PDF as DomPdf;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * The activity memo the system generates from what was captured, as a PDF in
 * the layout of the Board's internal memo template (files/MEMO Template .docx,
 * matched 25 October 2026): US Letter, the logo and the Board's name, INTERNAL
 * MEMO, TO / FROM / DATE / REF NO / SUBJECT, numbered sections with the risks
 * as bullets, the request for approval and the four signature blocks (the
 * Head's designation as signed, "Ag." when acting); then Annex: A, the Activity
 * Budget Request table with the signatures repeated, and the Participants table.
 *
 * Every figure is the planned (requested) amount from ActivityCosting, so the
 * memo and Annex A always agree with each other and with the activity's
 * stored total. Nothing is filled in that was not captured: what
 * is missing is listed by issues(), and the blocking ones stop a Head of
 * Department's submission.
 */
class MemoDocument
{
    public function __construct(private ParticipantChecks $checks, private DsaCalculator $dsa, private AppSettings $settings, private Signing $signing, private SignatureRegistry $signatureImages) {}

    /**
     * What is missing or inconsistent. Blocking items stop submission for
     * review; the others are shown so the originator can decide.
     *
     * @return list<array{message: string, blocking: bool}>
     */
    public function issues(Activity $activity): array
    {
        // Bring the computed lines up to date first, so what is checked is what the memo will print.
        if ($activity->status->isWithDepartment()) {
            $this->dsa->recalculate($activity);
            $activity->unsetRelation('participants')->unsetRelation('costs');
        }

        $activity->loadMissing(['locations.county', 'participants.staff', 'costs.category', 'costs.participant.staff', 'budgetLine']);
        $issues = [];
        $add = function (string $message, bool $blocking, bool $forHead = false) use (&$issues): void {
            $issues[] = ['message' => $message, 'blocking' => $blocking, 'for_head' => $forHead];
        };

        // The Head of Department gives the date; the reference (REF NO) is given automatically on first
        // submission (App\Services\MemoNumbering, November 2026).
        if ($activity->isDepartmentOriginated()) {
            if ($activity->issued_on === null) {
                $add('Give the date the memo is issued.', true, forHead: true);
            }
        }

        // A Regional Coordinator's memo comes from the region's approved workplan (November 2026): it names the
        // workplan activity it carries out. Another live memo on the same activity is shown, not blocked: a workplan
        // activity may be carried out more than once (no rule requires one memo each).
        if ($activity->originating_region_id) {
            if (! $activity->budget_line_id) {
                $add('Choose the activity from your region\'s approved workplan that this memo carries out.', true, forHead: true);
            } else {
                $others = Activity::query()->where('budget_line_id', $activity->budget_line_id)->whereKeyNot($activity->id)
                    ->whereNotIn('status', ActivityStatus::values(ActivityStatus::Draft, ActivityStatus::WithHod, ActivityStatus::ReturnedToPreparer, ActivityStatus::Declined, ActivityStatus::Cancelled))
                    ->get(['reference', 'memo_number', 'source_reference']);
                if ($others->isNotEmpty()) {
                    $add('This workplan activity already has '.$others->count().' other memo'.($others->count() === 1 ? '' : 's').' ('.$others->map(fn (Activity $a) => $a->memoReference() ?? $a->reference)->implode(', ').'). Make sure this one is not a duplicate.', false);
                }
            }
        }

        $twins = $activity->possibleDuplicates();
        if ($twins->isNotEmpty()) {
            $add('The same title and dates are already on '.$twins->map(fn (Activity $a) => ($a->memoReference() ?? $a->reference).' ('.$a->status->label().')')->implode(', ').'. Correct that memo instead of submitting a second one for the same activity.', false);
        }

        // The request for approval is the department's to write (5 November 2026); older drafts must add it before submitting.
        if ($activity->isDepartmentOriginated() && blank(trim((string) $activity->approval_request))) {
            $add('Write the request for approval (the closing section of the memo).', true);
        }

        if (blank($activity->justification)) {
            $add('Write the introduction and justification (section 1.0 of the memo).', true);
        }

        if ($activity->locations->isEmpty()) {
            $add('Add the venue or location.', true);
        }

        // The team may be officers, a group by number or external participants (a memo whose team is wholly external is valid).
        $staff = $activity->participants->where('is_external', false);
        if ($activity->participants->isEmpty()) {
            $add('Add at least one participant to the team.', true);
        }

        foreach ($this->checks->conflictsFor($activity) as $participantId => $clash) {
            $participant = $activity->participants->firstWhere('id', $participantId);
            if ($participant && blank($participant->conflict_reason)) {
                $add("{$participant->displayName()} is not available: already on another approved activity on some of these days. Remove them or ask for their release.", true);
            }
        }

        if (blank($activity->risks)) {
            $add('Key risks to be mitigated (section 3.0) is empty.', false);
        }

        if (! $activity->budget_line_id) {
            $add('No budget line is chosen, so the memo cannot say which vote the cost is charged to.', false);
        }

        if ($staff->isNotEmpty()) {
            if (! $this->dsa->appliesTo($activity)) {
                $add('No location has a county, so no DSA is included. Add the county if officers travel.', false);
            } else {
                $dsaPeople = $activity->costs->where('is_computed', true)->pluck('activity_participant_id')->all();
                foreach ($staff->reject(fn (ActivityParticipant $p) => $p->isUnpaidGroup() || in_array($p->id, $dsaPeople, true)) as $p) {
                    $grade = DsaRate::gradeFor($p->job_grade ?? $p->staff?->job_grade, $p->staff?->employment_type);
                    $add("No DSA rate was found for {$p->displayName()} (job grade ".($grade ?: 'not set').'), so no DSA is included for them.', false);
                }
            }
        }

        // Every external participant must be in the budget: a payment rate, and the line computed from it.
        $paidLines = $activity->costs->where('is_computed', true)->pluck('activity_participant_id')->all();
        foreach ($activity->participants->where('is_external', true) as $p) {
            if (! $p->hasPaymentRate()) {
                $add("{$p->displayName()} (external) has no payment rate, so nothing is included in the budget for them. Set a rate, or confirm they are not paid.", false);
            } elseif (! in_array($p->id, $paidLines, true)) {
                $add("{$p->displayName()}'s payment could not be worked out, so it is not in the budget. Check their rate and days.", true);
            }
        }

        $total = Money::toCents($activity->estimated_total);
        if ($total === 0) {
            $add('The budget has no cost lines yet; the memo would request KES 0.00.', false);
        }

        $pending = $this->checks->pendingStaff($activity->start_date, $activity->end_date, $activity->id);
        foreach ($staff as $p) {
            if (isset($pending[$p->staff_id])) {
                $add("{$p->displayName()} is also on a memo awaiting decision on overlapping days. If that memo is approved first, they will not be available.", false);
            }
        }

        return $issues;
    }

    /**
     * $byHead false: what an officer preparing the memo must complete; the reference and issue date are the Head's.
     *
     * @return list<string>
     */
    public function blockingIssues(Activity $activity, bool $byHead = true): array
    {
        return collect($this->issues($activity))->where('blocking', true)->when(! $byHead, fn ($c) => $c->where('for_head', false))->pluck('message')->values()->all();
    }

    /**
     * Everything the memo and its annexes print, figures in cents.
     *
     * @return array<string, mixed>
     */
    public function data(Activity $activity): array
    {
        // While the memo is still with the department, bring the computed lines (officers, groups, external payments)
        // up to date first, so a participant or rate added since the last save is in the budget, never a zero.
        if ($activity->status->isWithDepartment()) {
            $this->dsa->recalculate($activity);
            $activity->unsetRelation('participants')->unsetRelation('costs');
        }

        $activity->loadMissing([
            'organisingDepartment', 'budgetLine', 'locations.county', 'locations.constituency', 'locations.region',
            'participants.staff', 'participants.designation', 'participants.department', 'participants.releases', 'participants.costs',
            'preparedBy.designation', 'preparedBy.department', 'costs.category', 'costs.participant.designation', 'statusHistory.user.roles', 'creator.roles', 'responsibleHod', 'approver',
        ]);

        $lines = $activity->costs;
        $total = $lines->sum(fn (ActivityCost $c) => Money::toCents($c->estimated_amount));
        $submittedAt = $activity->statusHistory->first(fn (ActivityStatusHistory $h) => in_array($h->to_status, [ActivityStatus::UnderReview, ActivityStatus::AwaitingDecision], true))?->created_at;

        return [
            'activity' => $activity,
            'to' => 'Chief Executive Officer',
            'from' => $this->from($activity),
            // A Head's memo prints the date it is issued; an older memo, the date it was submitted, as before.
            'date' => $activity->issued_on ?? $submittedAt ?? today(),
            'refNo' => $activity->memo_number ?: ($activity->source_reference ?: $activity->reference),
            'period' => DsaPeriod::of($activity->start_date, max(1, (int) $activity->days)),
            'nightsBasis' => $this->settings->get('dsa_basis') !== DsaPeriod::BASIS_DAYS,
            'sections' => $this->sections($activity),
            'request' => $this->requestParagraph($activity, $total),
            // The request as the department typed it, one paragraph per blank-line break; empty keeps the standard wording.
            'requestTyped' => RichText::isHtml($activity->approval_request) ? [] : array_values(array_filter(array_map('trim', preg_split('/\R\s*\R/', (string) $activity->approval_request)))),
            // Formatted text, printed as written (App\Support\RichText).
            'requestHtml' => RichText::isHtml($activity->approval_request) ? RichText::clean($activity->approval_request) : null,
            'signatures' => $this->signatures($activity, $submittedAt),
            'total' => $total,
            'byCategory' => $this->byCategory($lines, $total),
            'byDepartment' => $this->byDepartment($activity, $lines, $total),
            'detailed' => $this->detailedBudget($activity, $lines),
            'itinerary' => $this->itinerary($activity),
            'externalPayments' => $this->externalPayments($activity, $lines),
            'internationalRates' => $this->internationalRates($activity, $lines),
            'adjusted' => $lines->contains(fn (ActivityCost $c) => $c->isOverridden()),
            'issues' => $this->issues($activity),
        ];
    }

    public function pdf(Activity $activity, ?User $user = null): DomPdf
    {
        // Subsetting embeds only the characters used (App\Support\DocumentFont), keeping the file small.
        // US Letter, as the Board's memo template (files/MEMO Template .docx).
        $pdf = Pdf::loadView('memos.document', $this->data($activity) + ['user' => $user])->setPaper('letter')->setOption('isFontSubsettingEnabled', true);

        // "Page n of N" needs the page count, which only exists once the document is laid out.
        $pdf->render();
        $dompdf = $pdf->getDomPDF();
        $canvas = $dompdf->getCanvas();
        $metrics = $dompdf->getFontMetrics();
        $font = $metrics->getFont(DocumentFont::NAME) ?? $metrics->getFont('DejaVu Sans');
        $canvas->page_text($canvas->get_width() - 100, $canvas->get_height() - 40, 'Page {PAGE_NUM} of {PAGE_COUNT}', $font, 8, [0, 0, 0]);

        return $pdf;
    }

    public function filename(Activity $activity): string
    {
        // The memo's reference number, made safe for a file name (OCEO/HR/ADM/001/2026 becomes OCEO_HR_ADM_001_2026.pdf).
        return FileName::fromReference($activity->memo_number ?: ($activity->source_reference ?: $activity->reference), 'pdf', 'memo-'.$activity->getKey());
    }

    /**
     * FROM: the designation of the Head of Department who issues the memo, as they signed it ("Ag." when
     * acting), e.g. "Manager, Information Communication Technology"; before it is signed, their designation
     * on the staff list. Never the department's name in place of a designation (4 November 2026).
     */
    private function from(Activity $activity): string
    {
        // The FROM line an officer typed on a memo they prepared (3 December 2026); never hard-wired to the Head or the officer.
        if (filled($activity->memo_from)) {
            return trim((string) $activity->memo_from);
        }

        if ($signed = $activity->signedDesignation()) {
            return $signed;
        }

        foreach ([$activity->responsibleHod, $activity->creator] as $user) {
            if ($user?->isMemoOriginator()) {
                return $user->signingDesignation();
            }
        }

        $department = $activity->organisingDepartment?->name;

        return 'Head of Department'.($department ? ", {$department}" : '');
    }

    /**
     * The numbered sections before the request for approval. Introduction, Objectives, Expected Outcomes and
     * Participants are four separate sections (3 December 2026); each is printed from its own field. Formatted text
     * (App\Support\RichText) prints as written; text saved before the editor was plain and keeps its old layout.
     *
     * @return list<array{number: string, heading: string, paragraphs: list<string>, bullets: list<string>, html: ?string}>
     */
    private function sections(Activity $activity): array
    {
        $sections = [
            $this->section('Introduction', $activity->justification, bulleted: false, always: true),
            $this->section('Objectives', $activity->purpose, bulleted: true, always: true),
            $this->section('Expected Outcomes', $activity->expected_outputs, bulleted: true),
            $this->participantsSection($activity),
            $this->section('Key Risks to be mitigated', $activity->risks, bulleted: true),
        ];

        foreach ((array) $activity->memo_sections as $extra) {
            if (filled($extra['heading'] ?? null) && filled(RichText::text($extra['body'] ?? null))) {
                $sections[] = $this->section((string) $extra['heading'], (string) $extra['body'], bulleted: false);
            }
        }

        return collect($sections)->filter()->values()->map(fn (array $s, int $i) => $s + ['number' => ($i + 1).'.0'])->all();
    }

    /**
     * Participants come from the team composition (3 December 2026), never typed: officers with designation and
     * department, groups by number, external participants by name. A memo saved before then, with no team yet,
     * keeps the text that was typed.
     *
     * @return array{heading: string, paragraphs: list<string>, bullets: list<string>, html: ?string}|null
     */
    private function participantsSection(Activity $activity): ?array
    {
        $activity->loadMissing(['participants.staff', 'participants.designation', 'participants.department']);

        $lines = $activity->participants->map(function (ActivityParticipant $p): string {
            $detail = match (true) {
                $p->is_external => $p->roleLabel(),
                $p->isGroup() => 'Group',
                default => collect([$p->designation?->name, $p->department?->name])->filter()->implode(', '),
            };

            return $p->displayName().($detail !== '' ? " ({$detail})" : '');
        })->filter()->values()->all();

        if ($lines === []) {
            return $this->section('Participants', $activity->target_audience, bulleted: false);
        }

        return ['heading' => 'Participants', 'paragraphs' => [], 'bullets' => $lines, 'html' => null];
    }

    /**
     * One section from one field, or null when the field is empty and the section is not always printed.
     * $bulleted: plain text is printed one bullet per line, as the template does.
     *
     * @return array{heading: string, paragraphs: list<string>, bullets: list<string>, html: ?string}|null
     */
    private function section(string $heading, ?string $value, bool $bulleted, bool $always = false): ?array
    {
        $empty = RichText::text($value) === '';
        if ($empty && ! $always) {
            return null;
        }

        return match (true) {
            RichText::isHtml($value) && ! $empty => ['heading' => $heading, 'paragraphs' => [], 'bullets' => [], 'html' => RichText::clean($value)],
            $bulleted && ! $empty => ['heading' => $heading, 'paragraphs' => [], 'bullets' => $this->lines($value), 'html' => null],
            default => ['heading' => $heading, 'paragraphs' => [(string) $value], 'bullets' => [], 'html' => null],
        };
    }

    /**
     * The non-empty lines of a text, without any bullet marks typed in front of them.
     *
     * @return list<string>
     */
    private function lines(?string $text): array
    {
        return array_values(array_filter(array_map(fn (string $l) => trim(ltrim(trim($l), "-•*\t ")), preg_split('/\R/', (string) $text))));
    }

    private function requestParagraph(Activity $activity, int $total): string
    {
        $people = $activity->participants->where('is_external', false)->sum(fn (ActivityParticipant $p) => $p->people());
        $externals = $activity->participants->where('is_external', true)->count();
        $team = $people.' '.($people === 1 ? 'officer' : 'officers').($externals ? " and {$externals} external ".($externals === 1 ? 'participant' : 'participants') : '');
        $vote = $activity->budgetLine ? 'charged under '.$activity->budgetLine->label() : 'charged to the department\'s vote';

        $nights = DsaPeriod::nightsFor($activity->days);

        return sprintf(
            'The estimated expenditure amounting to <strong>Kshs.%s</strong>, for %s over %d %s and %d %s (%s to %s) at %s, shall be %s. Details of the proposed participants and the corresponding budget breakdown are provided in Annex: A attached hereto.',
            e(number_format(intdiv($total, 100)).($total % 100 ? '.'.str_pad((string) ($total % 100), 2, '0', STR_PAD_LEFT) : '')), e($team), $activity->days, $activity->days === 1 ? 'day' : 'days',
            $nights, $nights === 1 ? 'night' : 'nights',
            e($activity->start_date->format('jS F Y')), e($activity->end_date->format('jS F Y')),
            e($activity->locationSummary() ?: 'the venue stated'), e($vote),
        );
    }

    /**
     * Prepared, reviewed, validated and approved, filled from the audit trail
     * of the latest round. A step not yet taken is left blank to be signed.
     *
     * @return list<array{label: string, name: ?string, designation: string, date: ?Carbon}>
     */
    private function signatures(Activity $activity, ?Carbon $submittedAt): array
    {
        // Forwards since the memo last left the department.
        $fromDepartment = [ActivityStatus::Draft, ActivityStatus::ReturnedToHod, ActivityStatus::WithHod];
        $lastSubmission = $activity->statusHistory->filter(fn (ActivityStatusHistory $h) => in_array($h->to_status, [ActivityStatus::UnderReview, ActivityStatus::AwaitingDecision], true) && in_array($h->from_status, $fromDepartment, true))->last();
        $forwards = $activity->statusHistory
            ->filter(fn (ActivityStatusHistory $h) => ! $lastSubmission || $h->id > $lastSubmission->id)
            ->filter(fn (ActivityStatusHistory $h) => $h->to_status === ActivityStatus::AwaitingDecision || ($h->to_status === ActivityStatus::UnderReview && $h->from_status === ActivityStatus::UnderReview));
        $by = fn (string $role) => $forwards->filter(fn (ActivityStatusHistory $h) => $h->user?->hasRole($role))->last();

        $acos = $by(User::ROLE_ASSISTANT_CHIEF_OF_STAFF);
        $cos = $by(User::ROLE_CHIEF_OF_STAFF);
        $preparer = $activity->creator;
        $department = $activity->organisingDepartment?->name;

        // The Head signs with their designation as recorded when they submitted ("Ag." if acting);
        // before that, with their designation on the staff list.
        $hodDesignation = $activity->signedDesignation()
            ?? ($preparer?->isMemoOriginator() ? $preparer->signingDesignation() : null);

        // Sent directly to the CEO: nobody reviews or validates it, so the block is left out. Otherwise one block,
        // "Reviewed & Validated By", signed for the Office of the CEO, in place of the separate ACOS and COS blocks (2 December 2026).
        $reviewer = $cos ?? $acos;
        $review = $activity->isDirectToCeo() ? [] : [
            ['action' => SigningAction::Validated, 'fallback' => SigningAction::Reviewed, 'label' => 'Reviewed & Validated By', 'name' => $reviewer?->user?->name, 'designation' => 'Office of the CEO', 'keep_designation' => true, 'date' => $reviewer?->created_at],
        ];

        // A decision the CEO gave outside the system and the Office recorded: the CEO's name and
        // signature are never put on the memo by the person who recorded it.
        $recorded = $activity->approved_at && $activity->approval_mode === DecisionMode::RecordedOnBehalf;

        $blocks = [
            $this->preparedBlock($activity, $preparer, $hodDesignation, $department, $submittedAt),
            ...$review,
            [
                'action' => SigningAction::Approved,
                'label' => 'Approved by',
                'name' => $activity->approved_at && ! $recorded ? ($activity->approver?->name ?? 'Chief Executive Officer') : null,
                'designation' => User::ROLES[User::ROLE_CEO],
                'date' => $recorded ? null : $activity->approved_at,
                'note' => $recorded ? 'Decision given outside the system (memo '.$activity->approval_reference.'), recorded by '.($activity->approver?->name ?? 'the Office of the CEO').' on '.$activity->approved_at->format('d/m/Y').'. Not signed in OCEO.' : null,
            ],
        ];

        return $this->withSignings($activity, $blocks);
    }

    /**
     * The "Prepared by" block. The person who prepared the memo and the person who signs it are not always the same
     * (3 December 2026), so a memo an officer prepared through a delegated link says both:
     *  - the officer signed it (officer_signs): the officer's name and designation, "on behalf of" the Head where it was
     *    prepared for them; the Head forwarding it does not replace that signature;
     *  - the Head signs it: the Head's block, with a line saying who prepared it for them.
     * "PREPARED BY" is what the officer typed (memo_prepared_by); the signer's name always comes from the signing record.
     *
     * @return array<string, mixed>
     */
    private function preparedBlock(Activity $activity, ?User $preparer, ?string $hodDesignation, ?string $department, ?Carbon $submittedAt): array
    {
        $block = [
            'action' => SigningAction::Prepared,
            'label' => 'Prepared by',
            'name' => $preparer?->name ?? $activity->submitted_by_name,
            'designation' => $activity->isPreparedOnBehalf()
                ? ($preparer?->roleLabel() ?? 'Office of the CEO').', on behalf of '.$activity->responsibleHodLabel().', Head of Department'.($department ? ", {$department}" : '')
                : ($hodDesignation ?? ($preparer?->roleLabel() ?? '')),
            'date' => $submittedAt,
        ];

        if (! $activity->isDelegated()) {
            return $block;
        }

        $officer = $activity->preparedBy;
        $typed = filled($activity->memo_prepared_by) ? trim((string) $activity->memo_prepared_by) : null;
        $officerLine = trim(($typed ?? $officer?->name ?? $activity->submitted_by_name).', '.($officer?->designation?->name ?? 'Officer'), ', ');

        if ($activity->officer_signs) {
            $head = $activity->responsibleHodLabel();
            $title = $officer?->designation?->name ?? 'Officer';

            return array_merge($block, [
                'name' => $officer?->name ?? $activity->submitted_by_name,
                'designation' => $activity->preparation_capacity === PreparationCapacity::ForOfficer || ! $head
                    ? trim($title.($officer?->department ? ', '.$officer->department->name : ''))
                    : $title.', on behalf of '.$head.', Head of Department'.($department ? ", {$department}" : ''),
                'keep_designation' => true,
                'officer' => true,
                'prepared_note' => $typed && $officer && mb_strtolower($typed) !== mb_strtolower($officer->name) ? "Prepared by {$typed}." : null,
            ]);
        }

        return array_merge($block, ['prepared_note' => "Prepared for the Head of Department by {$officerLine}."]);
    }

    /**
     * Puts each officer's signing on its block (App\Services\Signing): the signature, the time and the
     * verification code, only where the officer confirmed that step in the system, and only while the memo
     * still reads as it did when they signed. A signing made for an earlier version is shown as such,
     * without the signature. A block nobody signed in the system stays blank, as on older memos.
     *
     * @param  list<array<string, mixed>>  $blocks
     * @return list<array<string, mixed>>
     */
    private function withSignings(Activity $activity, array $blocks): array
    {
        $hash = $this->signing->fingerprint($activity);

        return array_map(function (array $block) use ($activity, $hash) {
            $signed = match (true) {
                // An officer's own signing as the preparer is checked against what they signed, not the Head's later forwarding.
                ($block['officer'] ?? false) => $this->signing->latestByStaff($activity, $block['action']),
                // A delegated memo the Head signs: only the Head's signing counts, never an earlier officer's.
                $block['action'] === SigningAction::Prepared && $activity->isDelegated() => $this->signing->latest($activity, $block['action'], $hash, accountsOnly: true),
                default => $this->signing->latest($activity, $block['action'], $hash)
                    ?? (isset($block['fallback']) ? $this->signing->latest($activity, $block['fallback'], $hash) : null),
            };
            // A memo being amended after a return: the earlier signing is superseded and the memo reads unsigned until
            // it is signed again on resubmission (the new signing then replaces it), so no "earlier version" note is printed.
            if (! $signed || (! $signed['valid'] && in_array($activity->status, [ActivityStatus::Draft, ActivityStatus::ReturnedToPreparer, ActivityStatus::ReturnedToHod, ActivityStatus::Returned], true))) {
                return $block + ['signed' => null];
            }

            $event = $signed['event'];
            $image = null;
            if ($signed['valid'] && $event->signature) {
                try {
                    $image = $this->signatureImages->dataUri($event->signature);
                } catch (\Throwable) {
                    $image = null; // An altered file is never shown.
                }
            }

            return array_merge($block, [
                // The block shows who actually signed, from the signing record, never from the request.
                'name' => $event->signer_name,
                'designation' => ($block['keep_designation'] ?? false) || ($block['action'] === SigningAction::Prepared && $activity->isPreparedOnBehalf()) ? $block['designation'] : ($event->designation ?: $block['designation']),
                'date' => $event->signed_at,
                'signed' => ['valid' => $signed['valid'], 'image' => $image, 'code' => $event->verification_code, 'at' => $event->signed_at, 'by_code' => $event->staff_id !== null],
            ]);
        }, $blocks);
    }

    /**
     * Annex A by cost item.
     *
     * @param  Collection<int, ActivityCost>  $lines
     * @return list<array{label: string, amount: int, share: int}>
     */
    private function byCategory(Collection $lines, int $total): array
    {
        return $lines->groupBy('cost_category_id')
            ->map(fn (Collection $group) => [
                'label' => (string) $group->first()->category?->name,
                'amount' => $group->sum(fn (ActivityCost $c) => Money::toCents($c->estimated_amount)),
                'sort' => (int) $group->first()->category?->sort_order,
            ])
            ->sortBy('sort')
            ->map(fn (array $r) => ['label' => $r['label'], 'amount' => $r['amount'], 'share' => $this->share($r['amount'], $total)])
            ->values()->all();
    }

    /**
     * Annex A by department: each officer's own lines under the department
     * they are in, external participants' lines, and the shared costs.
     *
     * @param  Collection<int, ActivityCost>  $lines
     * @return list<array{label: string, people: ?int, amount: int, share: int}>
     */
    private function byDepartment(Activity $activity, Collection $lines, int $total): array
    {
        $people = $activity->participants->keyBy('id');
        $rows = [];

        foreach ($lines as $line) {
            $person = $line->activity_participant_id ? $people->get($line->activity_participant_id) : null;
            $key = match (true) {
                $person === null => '~shared',
                $person->is_external => '~external',
                default => (string) ($person->department?->name ?? 'No department'),
            };
            $rows[$key] = ($rows[$key] ?? 0) + Money::toCents($line->estimated_amount);
        }

        $headcount = fn (string $key) => match ($key) {
            '~shared' => null,
            '~external' => $activity->participants->where('is_external', true)->count(),
            default => $activity->participants->where('is_external', false)->filter(fn ($p) => ($p->department?->name ?? 'No department') === $key)->sum(fn (ActivityParticipant $p) => $p->people()),
        };

        return collect($rows)
            ->sortKeys()
            ->map(fn (int $amount, string $key) => [
                'label' => match ($key) {
                    '~shared' => 'Shared costs (whole activity)',
                    '~external' => 'External participants',
                    default => $key,
                },
                'people' => $headcount($key),
                'amount' => $amount,
                'share' => $this->share($amount, $total),
            ])->values()->all();
    }

    /**
     * Annex B, in the template's columns. Identical per-person lines (same
     * item, designation, scale, days and rate) are grouped as one row with
     * the number of people, so the table reads like the paper budget.
     *
     * @param  Collection<int, ActivityCost>  $lines
     * @return list<array{item: string, category: string, scale: string, pax: ?int, days: ?string, rate: ?int, amount: int}>
     */
    private function detailedBudget(Activity $activity, Collection $lines): array
    {
        $people = $activity->participants->keyBy('id');
        $nightsBasis = $this->settings->get('dsa_basis') !== DsaPeriod::BASIS_DAYS;

        return $lines
            ->map(function (ActivityCost $line) use ($people, $nightsBasis) {
                $person = $line->activity_participant_id ? $people->get($line->activity_participant_id) : null;
                $amount = Money::toCents($line->estimated_amount);
                $item = $line->category?->name.($line->is_computed || blank($line->description) ? '' : ': '.$line->description).($line->isOverridden() ? ' (adjusted)' : '');
                $perPerson = ! $line->is_computed && $line->method()->isPerPerson();
                $quantity = $line->quantity !== null ? rtrim(rtrim((string) $line->quantity, '0'), '.') : null;

                // An external participant's payment says what its count is when it is not the column's (nights or days).
                $unit = $person?->is_external && $line->is_computed ? ($person->rate_unit ?? RateUnit::Night) : null;
                if ($unit && $quantity !== null && ($unit === RateUnit::Once || ($unit === RateUnit::Day) === $nightsBasis)) {
                    $quantity = $unit === RateUnit::Once ? 'once' : $quantity.' '.$unit->plural((int) $quantity);
                }

                return [
                    'id' => $line->id,
                    'item' => $item,
                    'category' => match (true) {
                        $person === null => 'Whole activity',
                        $person->isGroup() => (string) $person->group_label,
                        $person->is_external => 'External: '.($person->external_designation ?: ($person->external_category?->label() ?? 'Other')),
                        default => $person->designation?->name ?? 'Officer',
                    },
                    // The scale DSA is costed at: the officer's own, or their terms' (scale 10 for a casual, INTERN for an attachee);
                    // for an external participant paid at a DSA scale, that scale.
                    'scale' => match (true) {
                        $person === null => '',
                        $person->isInternationalRate() => 'Intl',
                        $person->is_external => $person->rate_source === ActivityParticipant::RATE_DSA ? (string) $person->job_grade : '',
                        default => (string) (DsaRate::normaliseGrade(DsaRate::gradeFor($person->job_grade, $person->staff?->employment_type)) ?? $person->job_grade ?? ''),
                    },
                    // Per person: the number of people on the line. A participant's own line: that participant's people.
                    'pax' => $perPerson ? (int) $line->quantity : ($person?->people()),
                    'merge' => $person !== null && ! $perPerson,
                    'days' => $perPerson ? ($line->method() === CostMethod::PerPersonPerDay ? (string) $line->days : null) : $quantity,
                    // Per person: the cost for one person. A fixed amount for the activity has no rate.
                    'rate' => match (true) {
                        $line->unit_rate !== null => Money::toCents($line->unit_rate),
                        $person !== null => $amount,
                        default => null,
                    },
                    'amount' => $amount,
                    'sort' => [(int) $line->category?->sort_order, $person === null ? 1 : 0],
                ];
            })
            ->groupBy(fn (array $r) => implode('|', [$r['item'], $r['category'], $r['scale'], $r['days'], $r['rate'], $r['merge'] ? $r['amount'] : 'line-'.$r['id']]))
            ->map(fn (Collection $group) => [
                'item' => $group->first()['item'],
                'category' => $group->first()['category'],
                'scale' => $group->first()['scale'],
                'pax' => $group->first()['pax'] === null ? null : $group->sum('pax'),
                'days' => $group->first()['days'],
                'rate' => $group->first()['rate'],
                'amount' => $group->sum('amount'),
                'sort' => $group->first()['sort'],
            ])
            ->sortBy([fn ($a, $b) => $a['sort'] <=> $b['sort'], fn ($a, $b) => strcmp($a['category'], $b['category'])])
            ->map(fn (array $r) => $this->reconciled(collect($r)->except('sort')->all()))
            ->values()->all();
    }

    /**
     * Makes a row read true: PAX × DAYS × RATE must equal AMOUNT, so the table adds up to the
     * total for groups, external participants, fixed costs and adjusted lines. When they differ the
     * rate is the amount shared across pax and days (the effective rate); when that does not divide
     * to the cent, the rate is left blank rather than showing a figure that does not multiply out.
     *
     * @param  array{item: string, category: string, scale: string, pax: ?int, days: ?string, rate: ?int, amount: int}  $row
     * @return array{item: string, category: string, scale: string, pax: ?int, days: ?string, rate: ?int, amount: int}
     */
    private function reconciled(array $row): array
    {
        if ($row['rate'] === null) {
            return $row;
        }

        $pax = $row['pax'] ?? 1;
        $days = $row['days'] === null ? 1 : (str_starts_with((string) $row['days'], 'once') ? 1 : (int) $row['days']);
        $factor = max(1, $pax) * max(1, $days);

        if ($row['amount'] !== $row['rate'] * $factor) {
            $row['rate'] = $row['amount'] % $factor === 0 ? intdiv($row['amount'], $factor) : null;
        }

        return $row;
    }

    /**
     * External participants paid a rate: who, their days and nights, the rate and what it comes to,
     * from the same computed line that is in the budget (one figure, never two).
     *
     * @param  Collection<int, ActivityCost>  $lines
     * @return list<array{name: string, designation: string, from: Carbon, to: Carbon, days: int, nights: int, rate: string, units: string, amount: int}>
     */
    private function externalPayments(Activity $activity, Collection $lines): array
    {
        return $activity->participants->filter(fn (ActivityParticipant $p) => $p->hasPaymentRate())
            ->map(function (ActivityParticipant $p) use ($activity, $lines) {
                $line = $lines->first(fn (ActivityCost $c) => $c->is_computed && (int) $c->activity_participant_id === (int) $p->id);
                $period = DsaPeriod::of($p->startOn($activity), max(1, $p->plannedDays($activity)));
                $unit = $p->rate_unit ?? RateUnit::Night;
                $units = $line?->quantity !== null ? (int) $line->quantity : $unit->units($period);

                // No computed line yet: work it out from the rate set for this participant, the same way DsaCalculator does.
                $rateCents = $line?->unit_rate !== null ? Money::toCents($line->unit_rate) : ($p->rate_source === ActivityParticipant::RATE_DSA
                    ? ($rate = DsaRate::lookup($p->job_grade, $activity->start_date)) ? Money::toCents($rate->amount) : 0
                    : Money::toCents($p->rate_amount));
                $amount = $line ? Money::toCents($line->estimated_amount) : $rateCents * $units;

                return [
                    'name' => $p->displayName(),
                    'designation' => (string) ($p->external_designation ?: $p->external_organisation),
                    'from' => $p->startOn($activity),
                    'to' => $p->endOn($activity),
                    'days' => $period->days,
                    'nights' => $period->nights(),
                    'rate' => ($rateCents > 0 ? Money::format($rateCents) : '').' '.strtolower($unit->label()).($p->rate_source === ActivityParticipant::RATE_DSA ? ' (DSA scale '.$p->job_grade.')' : '').($p->isInternationalRate() ? ' ('.$p->rate_currency.' '.Money::format(Money::toCents($p->rate_foreign_amount)).' at '.Currency::displayRate((string) $p->rate_exchange).')' : ''),
                    'units' => $unit === RateUnit::Once ? 'once' : $units.' '.$unit->plural($units),
                    'amount' => $amount,
                ];
            })->values()->all();
    }

    /**
     * Everyone paid at an international rate (4 December 2026): the rate as agreed in the foreign currency, what it was
     * converted to in shillings and the exchange that implies, and what it comes to, from the same computed line that is in
     * the budget. Shown so the approver can see how each shilling figure was reached.
     *
     * @param  Collection<int, ActivityCost>  $lines
     * @return list<array{name: string, who: string, per: string, currency: string, foreign: int, exchange: string, local: int, units: string, people: int, amount: int}>
     */
    private function internationalRates(Activity $activity, Collection $lines): array
    {
        return $activity->participants->filter(fn (ActivityParticipant $p) => $p->isInternationalRate())
            ->map(function (ActivityParticipant $p) use ($activity, $lines) {
                $line = $lines->first(fn (ActivityCost $c) => $c->is_computed && (int) $c->activity_participant_id === (int) $p->id);
                $unit = $p->rate_unit ?? RateUnit::Night;
                $units = $line?->quantity !== null ? (int) $line->quantity : $unit->units(DsaPeriod::of($p->startOn($activity), max(1, $p->plannedDays($activity))));
                $local = Money::toCents($p->rate_amount);

                return [
                    'name' => $p->displayName(),
                    'who' => $p->is_external ? 'External' : ($p->isGroup() ? 'Group' : 'Officer'),
                    'per' => strtolower($unit->label()),
                    'currency' => (string) $p->rate_currency,
                    'foreign' => Money::toCents($p->rate_foreign_amount),
                    'exchange' => Currency::displayRate((string) $p->rate_exchange),
                    'local' => $local,
                    'units' => $unit === RateUnit::Once ? 'once' : $units.' '.$unit->plural($units),
                    'people' => $p->people(),
                    'amount' => $line ? Money::toCents($line->estimated_amount) : $local * $units * $p->people(),
                ];
            })->values()->all();
    }

    /**
     * Annex C: who goes, and the days each one is on the activity.
     *
     * @return list<array<string, mixed>>
     */
    private function itinerary(Activity $activity): array
    {
        return $activity->participants
            ->sortBy(fn (ActivityParticipant $p) => sprintf('%d-%d-%s', $p->is_external ? 1 : 0, $p->role->rank(), mb_strtolower($p->displayName())))
            ->values()
            ->map(function (ActivityParticipant $p) use ($activity) {
                $release = $p->releases->last();
                $travel = $p->costs->first(fn (ActivityCost $c) => $c->travel_mode !== null)?->travel_mode?->label();

                return [
                    'name' => $p->isGroup() ? (string) $p->group_label : $p->displayName(),
                    'number' => $p->is_external ? '' : (string) $p->staff?->staff_number,
                    'designation' => match (true) {
                        $p->is_external => implode(', ', array_filter([$p->external_designation, $p->external_organisation])),
                        $p->isGroup() => $p->people().' officers ('.($p->isInternationalRate() ? 'international rate' : ($p->isUnpaidGroup() ? 'no pay' : 'scale '.$p->job_grade)).')',
                        default => (string) $p->designation?->name,
                    },
                    'department' => $p->is_external ? 'External' : (string) $p->department?->name,
                    'role' => $p->roleLabel(),
                    'from' => $p->startOn($activity),
                    'to' => $p->endOn($activity),
                    'days' => $p->plannedDays($activity),
                    'travel' => $travel,
                    'note' => $release ? $release->kindLabel().'; last day '.$release->last_day->format('d M Y') : null,
                ];
            })->all();
    }

    private function share(int $amount, int $total): int
    {
        return $total > 0 ? intdiv($amount * 1000 + 5 * $total, $total * 10) : 0;
    }
}
