<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\NormalisesRfid;
use App\Models\Employee;
use App\Models\SchoolYear;
use App\Models\Student;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class RecordAttendanceScanRequest extends FormRequest
{
    use NormalisesRfid;

    public const NO_ACTIVE_YEAR_MESSAGE = 'No school year is active.';

    public const NO_ACTIVE_YEAR_KEY = 'school_year';

    private ?SchoolYear $activeSchoolYear = null;

    private ?Employee $cardEmployee = null;

    private bool $isCardEmployeeResolved = false;

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'rfid' => $this->buildRfidRules(),
        ];
    }

    /**
     * Get the "after" validation callables for the request.
     */
    public function after(): array
    {
        return [
            fn (Validator $validator) => $this->rejectMissingActiveYear($validator),
        ];
    }

    public function findActiveSchoolYear(): ?SchoolYear
    {
        return $this->activeSchoolYear ??= SchoolYear::where('is_active', true)->first();
    }

    // an active employee holding the card; a student who holds the same card still wins in the controller
    public function findCardEmployee(): ?Employee
    {
        if (! $this->isCardEmployeeResolved) {
            $this->cardEmployee = Employee::active()->where('rfid', $this->input('rfid'))->first();
            $this->isCardEmployeeResolved = true;
        }

        return $this->cardEmployee;
    }

    public function isEmployeeCard(): bool
    {
        return ! Student::where('rfid', $this->input('rfid'))->exists() && $this->findCardEmployee() !== null;
    }

    // a student or unknown card still gets the 422 before the controller lookup; an employee tap never needs a school year
    private function rejectMissingActiveYear(Validator $validator): void
    {
        if ($validator->errors()->isNotEmpty() || $this->findActiveSchoolYear() || $this->isEmployeeCard()) {
            return;
        }

        $validator->errors()->add(self::NO_ACTIVE_YEAR_KEY, self::NO_ACTIVE_YEAR_MESSAGE);
    }
}
