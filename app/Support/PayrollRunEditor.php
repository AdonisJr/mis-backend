<?php

namespace App\Support;

use App\Models\PayrollRun;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/** The checks and side effects the compute, exclusion and adjustment routes share; the caller has already locked the run row. */
class PayrollRunEditor
{
    public const NOT_EDITABLE_MESSAGE = 'Only a draft or computed payroll run can change.';

    public const COMPUTE_FIRST_MESSAGE = 'Compute the whole run first.';

    public const NOT_IN_RUN_MESSAGE = 'The employee is not in this payroll run.';

    private PayrollRunBuilder $builder;

    public function __construct(private readonly PayrollRun $run)
    {
        $this->builder = new PayrollRunBuilder($run);
    }

    public function assertEditable(): void
    {
        if (! $this->run->isEditable()) {
            throw ValidationException::withMessages(['status' => self::NOT_EDITABLE_MESSAGE]);
        }
    }

    // an edit to the run's inputs makes the user a preparer, so they cannot approve it
    public function recordPreparer(User $user): void
    {
        $this->run->addPreparer($user);
    }

    public function isInRun(int $employeeId): bool
    {
        return in_array($employeeId, $this->builder->listEmployeeIds(), true);
    }

    public function assertEmployeeInRun(int $employeeId): void
    {
        if (! $this->isInRun($employeeId)) {
            throw ValidationException::withMessages(['employee_id' => self::NOT_IN_RUN_MESSAGE]);
        }
    }

    public function assertComputed(): void
    {
        if (! $this->run->isComputed()) {
            throw ValidationException::withMessages(['employee_id' => self::COMPUTE_FIRST_MESSAGE]);
        }
    }

    // a draft run has no lines yet; a computed one keeps its line in step with the changed input
    public function refreshEmployee(int $employeeId): void
    {
        if ($this->run->isComputed() && $this->isInRun($employeeId)) {
            $this->builder->computeEmployee($employeeId);
        }
    }

    public function removeEmployee(int $employeeId): void
    {
        if ($this->run->isComputed()) {
            $this->builder->removeEmployee($employeeId);
        }
    }
}
