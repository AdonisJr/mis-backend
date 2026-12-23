<?php

namespace App\Http\Requests;

use App\Models\Employee;
use App\Models\LeaveType;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreLeaveTypeRequest extends FormRequest
{
    public const UNPAID_RULES_MESSAGE = 'An unpaid leave type cannot accrue or carry over.';

    public const PER_REQUEST_RULES_MESSAGE = 'A leave type with a per-request limit cannot accrue or carry over.';

    public const DAYS_MAX = 366;

    public const MONTHS_MAX = 600;

    public const EXPIRY_MONTHS_MAX = 12;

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
            'code' => ['required', 'string', 'max:20', 'regex:/^[A-Z0-9_]+$/'],
            'name' => ['required', 'string', 'max:100'],
            'is_paid' => ['required', 'boolean'],
            'is_cash_convertible' => ['sometimes', 'boolean'],
            'is_half_day_allowed' => ['required', 'boolean'],
            'requires_confirmation' => ['required', 'boolean'],
            'eligible_sex' => ['nullable', 'string', Rule::in(Employee::SEXES)],
            'eligible_employment_types' => ['nullable', 'array'],
            'eligible_employment_types.*' => ['string', 'distinct', Rule::in(Employee::EMPLOYMENT_TYPES)],
            'min_service_months' => ['bail', 'nullable', 'integer', StoreSectionRequest::WHOLE_NUMBER_RULE, 'between:0,'.self::MONTHS_MAX],
            'accrual_method' => ['required', 'string', Rule::in(LeaveType::ACCRUAL_METHODS)],
            'accrual_days' => ['bail', 'required_if:accrual_method,'.LeaveType::ACCRUAL_YEARLY.','.LeaveType::ACCRUAL_MONTHLY, 'nullable', ...self::buildDaysRules()],
            'accrual_cap_days' => ['bail', 'nullable', ...self::buildDaysRules()],
            'is_carry_over_allowed' => ['required', 'boolean'],
            'carry_over_max_days' => ['bail', 'nullable', ...self::buildDaysRules()],
            'carry_over_expiry_months' => ['bail', 'nullable', 'integer', StoreSectionRequest::WHOLE_NUMBER_RULE, 'between:1,'.self::EXPIRY_MONTHS_MAX],
            'max_days_per_request' => ['bail', 'nullable', ...self::buildDaysRules()],
        ];
    }

    /**
     * Get the "after" validation callables for the request.
     */
    public function after(): array
    {
        return [
            fn (Validator $validator) => $this->rejectTakenCode($validator),
            fn (Validator $validator) => $this->rejectTakenName($validator),
            fn (Validator $validator) => $this->rejectUnpaidRules($validator),
            fn (Validator $validator) => $this->rejectPerRequestRules($validator),
        ];
    }

    /** @return list<string> a positive amount of days with at most 2 decimals */
    public static function buildDaysRules(): array
    {
        return ['numeric', 'decimal:0,2', 'gt:0', 'max:'.self::DAYS_MAX];
    }

    /** @return array<string, mixed> the leave type columns; the accrual and carry-over values are null when their switch is off */
    public function buildTypeAttributes(): array
    {
        $validatedFields = $this->validated();
        $isAccruing = $validatedFields['accrual_method'] !== LeaveType::ACCRUAL_NONE;
        $isCarryingOver = $this->boolean('is_carry_over_allowed');
        $employmentTypes = array_values($validatedFields['eligible_employment_types'] ?? []);

        $typeAttributes = [
            'code' => $validatedFields['code'],
            'name' => $validatedFields['name'],
            'is_paid' => $this->boolean('is_paid'),
            'is_half_day_allowed' => $this->boolean('is_half_day_allowed'),
            'requires_confirmation' => $this->boolean('requires_confirmation'),
            'eligible_sex' => $validatedFields['eligible_sex'] ?? null,
            'eligible_employment_types' => $employmentTypes === [] ? null : $employmentTypes,
            'min_service_months' => (int) ($validatedFields['min_service_months'] ?? 0),
            'accrual_method' => $validatedFields['accrual_method'],
            'accrual_days' => $isAccruing ? $validatedFields['accrual_days'] : null,
            'accrual_cap_days' => $isAccruing ? ($validatedFields['accrual_cap_days'] ?? null) : null,
            'is_carry_over_allowed' => $isCarryingOver,
            'carry_over_max_days' => $isCarryingOver ? ($validatedFields['carry_over_max_days'] ?? null) : null,
            'carry_over_expiry_months' => $isCarryingOver && isset($validatedFields['carry_over_expiry_months']) ? (int) $validatedFields['carry_over_expiry_months'] : null,
            'max_days_per_request' => $validatedFields['max_days_per_request'] ?? null,
        ];

        // a left-out flag keeps the stored value
        return $this->has('is_cash_convertible') ? [...$typeAttributes, 'is_cash_convertible' => $this->boolean('is_cash_convertible')] : $typeAttributes;
    }

    protected function prepareForValidation(): void
    {
        $typeCode = $this->input('code');

        if (! is_string($typeCode)) {
            return;
        }

        // stored upper-case, so a case-insensitive uniqueness check needs no special index
        $this->merge(['code' => mb_strtoupper(trim($typeCode))]);
    }

    protected function findOwnId(): ?int
    {
        return null;
    }

    private function isAccruing(): bool
    {
        return in_array($this->input('accrual_method'), [LeaveType::ACCRUAL_YEARLY, LeaveType::ACCRUAL_MONTHLY], true);
    }

    private function rejectTakenCode(Validator $validator): void
    {
        $isTaken = ! $validator->errors()->has('code')
            && LeaveType::withSameCode($this->input('code'))->when($this->findOwnId() !== null, fn ($query) => $query->whereKeyNot($this->findOwnId()))->exists();

        if ($isTaken) {
            $validator->errors()->add('code', StoreDepartmentRequest::CODE_TAKEN_MESSAGE);
        }
    }

    private function rejectTakenName(Validator $validator): void
    {
        $isTaken = ! $validator->errors()->has('name')
            && LeaveType::withSameName($this->input('name'))->when($this->findOwnId() !== null, fn ($query) => $query->whereKeyNot($this->findOwnId()))->exists();

        if ($isTaken) {
            $validator->errors()->add('name', StoreDepartmentRequest::NAME_TAKEN_MESSAGE);
        }
    }

    private function rejectUnpaidRules(Validator $validator): void
    {
        if ($validator->errors()->isNotEmpty() || $this->boolean('is_paid')) {
            return;
        }

        $this->addRuleConflicts($validator, self::UNPAID_RULES_MESSAGE);
    }

    private function rejectPerRequestRules(Validator $validator): void
    {
        if ($validator->errors()->isNotEmpty() || $this->input('max_days_per_request') === null) {
            return;
        }

        $this->addRuleConflicts($validator, self::PER_REQUEST_RULES_MESSAGE);
    }

    private function addRuleConflicts(Validator $validator, string $message): void
    {
        if ($this->isAccruing()) {
            $validator->errors()->add('accrual_method', $message);
        }

        if ($this->boolean('is_carry_over_allowed')) {
            $validator->errors()->add('is_carry_over_allowed', $message);
        }
    }
}
