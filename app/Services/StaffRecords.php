<?php

namespace App\Services;

use App\Enums\EmploymentType;
use App\Exceptions\ActivityWorkflowException;
use App\Models\Department;
use App\Models\DsaRate;
use App\Models\Staff;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Adding and correcting officers on the staff list (MD-01). The Office of the
 * CEO maintains every record. A Head of Department may add an officer who is
 * missing, so they can build a team without waiting, and may correct only the
 * records they added; they cannot deactivate anyone.
 */
class StaffRecords
{
    /** The department that keeps the staff register until Settings › Thresholds names another. */
    public const DEFAULT_REGISTER_DEPARTMENT = 'Human Resources';

    public function __construct(private AppSettings $settings) {}

    /**
     * @param  array{staff_number: ?string, name: string, employment_type?: string, contract_ends_on?: ?string, email?: ?string, phone?: ?string, department_id: int|string, designation_id?: mixed, job_grade?: ?string, office_id?: mixed, is_active?: bool}  $attributes
     */
    public function save(array $attributes, User $user, ?Staff $staff = null): Staff
    {
        if (! $this->mayEdit($user, $staff)) {
            throw new AuthorizationException($staff ? 'Only the Office of the CEO can change an officer you did not add.' : 'You are not permitted to add officers.');
        }

        if (! $user->can('reference.manage')) {
            // Activation is the Office of the CEO's decision.
            unset($attributes['is_active']);
        }

        $this->assertNotDuplicate($attributes, $staff);

        $attributes = array_merge($attributes, [
            'staff_number' => filled($attributes['staff_number'] ?? null) ? strtoupper(trim($attributes['staff_number'])) : null,
            'job_grade' => filled($attributes['job_grade'] ?? null) ? (DsaRate::normaliseGrade($attributes['job_grade']) ?? strtoupper(trim($attributes['job_grade']))) : null,
        ]);

        // Every casual is on DSA scale 10; an attachee without a job grade is costed at the INTERN rate.
        $type = EmploymentType::tryFrom((string) ($attributes['employment_type'] ?? '')) ?? $staff?->employment_type ?? EmploymentType::Permanent;
        if ($type->hasFixedDsaGrade() || ($attributes['job_grade'] === null && $type->defaultDsaGrade() !== null)) {
            $attributes['job_grade'] = $type->defaultDsaGrade();
        }

        if (array_key_exists('is_active', $attributes)) {
            $attributes['exited_on'] = $attributes['is_active'] ? null : ($staff?->exited_on ?? today());
        }

        if ($staff) {
            $staff->update($attributes);

            return $staff;
        }

        return Staff::create($attributes + [
            'is_active' => true,
            'source' => $user->can('reference.manage') || $this->mayRegister($user) ? 'manual' : 'department',
            'joined_on' => today(),
            'created_by' => $user->id,
        ]);
    }

    /**
     * Registering staff on the staff list (3 December 2026): the CEO and the System Administrator (`staff.directory`, who
     * maintain the HR register), and the Head of the department that keeps the staff register (`staff.register`, and their
     * department is the one named in Settings › Thresholds). It gives no system access to the officer registered: accounts
     * and roles are made separately (User accounts, App\Services\StaffChanges). The Chief of Staff and the Assistant
     * keep only what they had: adding a missing officer from a memo's team.
     */
    public function mayRegister(User $user): bool
    {
        return $user->can('staff.directory') || ($user->can('staff.register') && $this->keepsRegister($user));
    }

    /** Whether the user's department is the one that keeps the staff register. */
    public function keepsRegister(User $user): bool
    {
        $id = $this->settings->int('hr_department_id');
        $department = $id > 0
            ? Department::query()->find($id)
            : Department::query()->whereRaw('LOWER(name) = ?', [mb_strtolower(self::DEFAULT_REGISTER_DEPARTMENT)])->first();

        return $department !== null && (int) $user->department_id === (int) $department->id;
    }

    /** Null staff means adding a new officer. */
    public function mayEdit(User $user, ?Staff $staff = null): bool
    {
        if ($user->can('reference.manage') || $this->mayRegister($user)) {
            return true;
        }

        if (! $user->can('staff.add')) {
            return false;
        }

        return $staff === null || (int) $staff->created_by === $user->id;
    }

    /**
     * The same officer is never on the list twice: the PF number and the email are unique, and an officer with
     * no PF number (a casual or attachee) cannot be added again under the same name in the same department.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function assertNotDuplicate(array $attributes, ?Staff $staff): void
    {
        $others = fn () => Staff::withTrashed()->when($staff, fn ($q) => $q->whereKeyNot($staff->id));

        $number = filled($attributes['staff_number'] ?? null) ? strtoupper(trim((string) $attributes['staff_number'])) : null;
        if ($number && $others()->where('staff_number', $number)->exists()) {
            throw new ActivityWorkflowException("PF number {$number} is already on the staff list.");
        }

        $email = filled($attributes['email'] ?? null) ? mb_strtolower(trim((string) $attributes['email'])) : null;
        if ($email && ($staff === null || mb_strtolower((string) $staff->email) !== $email) && $others()->whereRaw('LOWER(email) = ?', [$email])->exists()) {
            throw new ActivityWorkflowException("The email {$email} already belongs to an officer on the staff list.");
        }

        $name = trim((string) ($attributes['name'] ?? ''));
        if ($staff === null && ! $number && $name !== '' && $others()->whereNull('staff_number')->whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->where('department_id', $attributes['department_id'] ?? null)->exists()) {
            throw new ActivityWorkflowException("{$name} (no PF number) is already on the staff list in that department.");
        }
    }
}
