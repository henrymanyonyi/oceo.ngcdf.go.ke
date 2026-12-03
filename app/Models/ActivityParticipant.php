<?php

namespace App\Models;

use App\Enums\ExternalCategory;
use App\Enums\ParticipantRole;
use App\Enums\ParticipationStatus;
use App\Enums\RateUnit;
use App\Models\Concerns\Auditable;
use App\Support\Currency;
use App\Support\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * A staff member (or external person) on an activity. Department, designation
 * and office are a snapshot taken when they were added.
 */
class ActivityParticipant extends Model
{
    use Auditable;

    /** An external participant paid at a DSA scale's standard rate (the scale is kept in job_grade). */
    public const RATE_DSA = 'dsa';

    /** An external participant paid an amount typed in, per night, per day or once. */
    public const RATE_CUSTOM = 'custom';

    /** A rate agreed in a foreign currency (4 December 2026), with what it converts to in Kenya shillings. Any participant may carry one. */
    public const RATE_INTERNATIONAL = 'international';

    protected $fillable = [
        'activity_id',
        'staff_id',
        'is_external',
        'external_name',
        'external_organisation',
        'external_category',
        'external_designation',
        'group_label',
        'headcount',
        'department_id',
        'designation_id',
        'office_id',
        'job_grade',
        'rate_source',
        'rate_amount',
        'rate_currency',
        'rate_foreign_amount',
        'rate_exchange',
        'rate_unit',
        'role',
        'role_other',
        'start_date',
        'end_date',
        'status',
        'days_planned',
        'days_attended',
        'remarks',
        'conflict_reason',
    ];

    protected function casts(): array
    {
        return [
            'is_external' => 'boolean',
            'headcount' => 'integer',
            'external_category' => ExternalCategory::class,
            'role' => ParticipantRole::class,
            'rate_amount' => 'decimal:2',
            'rate_foreign_amount' => 'decimal:2',
            'rate_exchange' => 'decimal:6',
            'rate_unit' => RateUnit::class,
            'status' => ParticipationStatus::class,
            'start_date' => 'date',
            'end_date' => 'date',
        ];
    }

    /** @return BelongsTo<Activity, $this> */
    public function activity(): BelongsTo
    {
        return $this->belongsTo(Activity::class);
    }

    /** @return BelongsTo<Staff, $this> */
    public function staff(): BelongsTo
    {
        return $this->belongsTo(Staff::class)->withTrashed();
    }

    /** @return BelongsTo<Department, $this> */
    public function department(): BelongsTo
    {
        return $this->belongsTo(Department::class);
    }

    /** @return BelongsTo<Designation, $this> */
    public function designation(): BelongsTo
    {
        return $this->belongsTo(Designation::class);
    }

    /** @return BelongsTo<Office, $this> */
    public function office(): BelongsTo
    {
        return $this->belongsTo(Office::class);
    }

    /** @return HasMany<ParticipantRelease, $this> */
    public function releases(): HasMany
    {
        return $this->hasMany(ParticipantRelease::class, 'activity_participant_id')->orderBy('id');
    }

    /** @return HasMany<ActivityCost, $this> */
    public function costs(): HasMany
    {
        return $this->hasMany(ActivityCost::class);
    }

    public function displayName(): string
    {
        return match (true) {
            $this->is_external => (string) $this->external_name,
            $this->isGroup() => $this->headcount.' × '.$this->group_label,
            default => (string) $this->staff?->name,
        };
    }

    /** The role as shown: the words typed in for Other (specify). */
    public function roleLabel(): string
    {
        return $this->role === ParticipantRole::Other && filled($this->role_other)
            ? (string) $this->role_other
            : $this->role->label();
    }

    /** An external participant with a payment rate, paid by a computed cost line (App\Services\DsaCalculator). */
    public function hasPaymentRate(): bool
    {
        return $this->is_external && in_array($this->rate_source, [self::RATE_DSA, self::RATE_CUSTOM, self::RATE_INTERNATIONAL], true);
    }

    /** Paid at an international rate (any participant): a foreign-currency rate and its Kenya shillings equivalent. */
    public function isInternationalRate(): bool
    {
        return $this->rate_source === self::RATE_INTERNATIONAL && $this->rate_amount !== null;
    }

    /** "USD 200.00 per night, taken at KES 129.50 (KES 25,900.00)", for lists and the memo. Null when not international. */
    public function internationalLabel(): ?string
    {
        if (! $this->isInternationalRate()) {
            return null;
        }

        $unit = strtolower(($this->rate_unit ?? RateUnit::Night)->label());

        return sprintf('%s %s %s, converted at KES %s to the %s = KES %s %s', $this->rate_currency, Money::format(Money::toCents($this->rate_foreign_amount)), $unit,
            Currency::displayRate((string) $this->rate_exchange), $this->rate_currency, Money::format(Money::toCents($this->rate_amount)), $unit);
    }

    /** "DSA scale 6, per night" or "Custom, KES 5,000.00 per day", for lists. */
    public function rateLabel(): ?string
    {
        if ($this->isInternationalRate()) {
            $unit = strtolower(($this->rate_unit ?? RateUnit::Night)->label());

            return sprintf('International, %s %s %s (KES %s)', $this->rate_currency, Money::format(Money::toCents($this->rate_foreign_amount)), $unit, Money::format(Money::toCents($this->rate_amount)));
        }
        if (! $this->hasPaymentRate()) {
            return null;
        }

        $unit = strtolower(($this->rate_unit ?? RateUnit::Night)->label());

        return $this->rate_source === self::RATE_DSA
            ? 'DSA scale '.$this->job_grade.', '.$unit
            : 'KES '.Money::format(Money::toCents($this->rate_amount)).' '.$unit;
    }

    /** Officers added by number without names (e.g. 10 FAMs): no staff record, no availability or field-day checks. */
    public function isGroup(): bool
    {
        return $this->group_label !== null;
    }

    /** The value of the group form's "DSA scale" list that means no pay: the group is on the team but gets no DSA. */
    public const NO_PAY = 'NONE';

    /** A group by number that is not paid: no DSA scale (3 December 2026). Its line stays on the team and in the annex, with no cost. */
    public function isUnpaidGroup(): bool
    {
        return $this->isGroup() && blank($this->job_grade) && ! $this->isInternationalRate();
    }

    /** How many people this line is: the group's number, otherwise one. */
    public function people(): int
    {
        return max(1, (int) ($this->headcount ?? 1));
    }

    /** First day this person is on the activity (their own date, else the activity's). */
    public function startOn(Activity $activity): Carbon
    {
        return $this->start_date ?? $activity->start_date;
    }

    public function endOn(Activity $activity): Carbon
    {
        return $this->end_date ?? $activity->end_date;
    }

    /** Planned days for this person: their own dates, else an explicit day count, else the whole activity. */
    public function plannedDays(Activity $activity): int
    {
        if ($this->start_date && $this->end_date) {
            return (int) $this->start_date->diffInDays($this->end_date) + 1;
        }

        return $this->days_planned ?? $activity->days;
    }

    /** Takes part on only some of the activity's days. */
    public function isPartial(Activity $activity): bool
    {
        return $this->plannedDays($activity) < $activity->days;
    }

    /** Copy the staff member's current department/designation/office onto this record. */
    public function snapshotFrom(Staff $staff): static
    {
        $this->department_id = $staff->department_id;
        $this->designation_id = $staff->designation_id;
        $this->office_id = $staff->office_id;
        $this->job_grade = $staff->job_grade;

        return $this;
    }
}
