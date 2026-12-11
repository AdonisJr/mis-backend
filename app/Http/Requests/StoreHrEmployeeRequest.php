<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\ValidatesLinkableUser;
use App\Models\Department;
use App\Models\Employee;
use App\Models\Position;
use App\Models\User;
use App\Support\SensitiveFieldFormatter;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

class StoreHrEmployeeRequest extends FormRequest
{
    use ValidatesLinkableUser;

    private const PLAIN_COLUMNS = [
        'last_name', 'first_name', 'middle_name', 'suffix', 'sex', 'birth_date', 'civil_status', 'address', 'contact',
        'personal_email', 'emergency_contact_name', 'emergency_contact_relationship', 'emergency_contact_number',
        'department_id', 'position_id', 'employment_type', 'hire_date', 'regularization_date',
        'is_substituted_filing', 'is_minimum_wage_earner', 'pay_basis', 'payment_method', 'bank_name',
    ];

    // digits only after the separators are stripped; the stored value is formatted by SensitiveFieldFormatter
    private const SENSITIVE_PATTERNS = [
        'tin' => '/\A([0-9]{9}|[0-9]{12})\z/',
        'sss_no' => '/\A[0-9]{10}\z/',
        'philhealth_no' => '/\A[0-9]{12}\z/',
        'pagibig_mid' => '/\A[0-9]{12}\z/',
        'bank_account_no' => '/\A[0-9]{6,20}\z/',
    ];

    private const DATE_FORMAT_RULE = 'date_format:Y-m-d';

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
            ...$this->buildPersonalRules(),
            ...$this->buildEmploymentRules(),
            ...$this->buildSensitiveRules(),
            ...$this->buildExtraRules(),
        ];
    }

    /**
     * Get the "after" validation callables for the request.
     */
    public function after(): array
    {
        return [fn (Validator $validator) => $this->rejectUnlinkableUser($validator, null)];
    }

    /**
     * @return array<string, mixed> the employee columns; an optional plain column left out of the body is cleared, a sensitive one is kept
     */
    public function buildEmployeeAttributes(): array
    {
        $validatedFields = $this->validated();
        $employeeAttributes = [];

        foreach (self::PLAIN_COLUMNS as $column) {
            $employeeAttributes[$column] = $validatedFields[$column] ?? null;
        }

        return [...$employeeAttributes, ...$this->buildSensitiveAttributes($validatedFields)];
    }

    protected function prepareForValidation(): void
    {
        $strippedFields = [];

        foreach (array_keys(self::SENSITIVE_PATTERNS) as $field) {
            $fieldValue = $this->input($field);

            if (is_string($fieldValue)) {
                $strippedFields[$field] = str_replace([' ', SensitiveFieldFormatter::SEPARATOR], '', $fieldValue);
            }
        }

        $this->merge($strippedFields);
    }

    /**
     * @return array<string, mixed>
     */
    protected function buildExtraRules(): array
    {
        return ['user_id' => ['bail', 'nullable', 'integer', StoreSectionRequest::WHOLE_NUMBER_RULE, Rule::exists(User::class, 'id')]];
    }

    /**
     * @return list<string>
     */
    protected function buildSensitivePresence(): array
    {
        return ['nullable'];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildPersonalRules(): array
    {
        return [
            'last_name' => ['required', 'string', 'max:100'],
            'first_name' => ['required', 'string', 'max:100'],
            'middle_name' => ['nullable', 'string', 'max:100'],
            'suffix' => ['nullable', 'string', 'max:20'],
            'sex' => ['required', 'string', Rule::in(Employee::SEXES)],
            'birth_date' => ['nullable', self::DATE_FORMAT_RULE, 'before:today'],
            'civil_status' => ['nullable', 'string', Rule::in(Employee::CIVIL_STATUSES)],
            'address' => ['nullable', 'string', 'max:500'],
            'contact' => ['nullable', 'string', 'max:20'],
            'personal_email' => ['nullable', 'email', 'max:150'],
            'emergency_contact_name' => ['nullable', 'string', 'max:150'],
            'emergency_contact_relationship' => ['nullable', 'string', 'max:50'],
            'emergency_contact_number' => ['nullable', 'string', 'max:20'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildEmploymentRules(): array
    {
        return [
            'department_id' => ['bail', 'nullable', 'integer', StoreSectionRequest::WHOLE_NUMBER_RULE, Rule::exists(Department::class, 'id')->where(fn (QueryBuilder $query) => $this->buildCatalogScope($query, 'department_id'))],
            'position_id' => ['bail', 'nullable', 'integer', StoreSectionRequest::WHOLE_NUMBER_RULE, Rule::exists(Position::class, 'id')->where(fn (QueryBuilder $query) => $this->buildCatalogScope($query, 'position_id'))],
            'employment_type' => ['required', 'string', Rule::in(Employee::EMPLOYMENT_TYPES)],
            'hire_date' => ['required', self::DATE_FORMAT_RULE],
            'regularization_date' => ['nullable', self::DATE_FORMAT_RULE, 'after_or_equal:hire_date'],
            'is_substituted_filing' => ['required', 'boolean'],
            'is_minimum_wage_earner' => ['required', 'boolean'],
            'pay_basis' => ['nullable', 'string', Rule::in(Employee::PAY_BASES)],
            'payment_method' => ['nullable', 'string', Rule::in(Employee::PAYMENT_METHODS)],
            'bank_name' => ['nullable', 'string', 'max:100'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function buildSensitiveRules(): array
    {
        $sensitiveRules = [];

        foreach (self::SENSITIVE_PATTERNS as $field => $pattern) {
            $sensitiveRules[$field] = [...$this->buildSensitivePresence(), 'string', 'regex:'.$pattern];
        }

        $sensitiveRules['bank_account_no'] = [...$this->buildSensitivePresence(), 'required_if:payment_method,'.Employee::PAYMENT_METHOD_BANK, 'string', 'regex:'.self::SENSITIVE_PATTERNS['bank_account_no']];

        return $sensitiveRules;
    }

    // an active catalog row only; an update also keeps the row the employee already holds
    protected function buildCatalogScope(QueryBuilder $catalogQuery, string $column): void
    {
        $catalogQuery->where('is_active', true);
    }

    /**
     * @param  array<string, mixed>  $validatedFields
     * @return array<string, string|null>
     */
    private function buildSensitiveAttributes(array $validatedFields): array
    {
        $sensitiveAttributes = [];

        foreach (Employee::SENSITIVE_FIELDS as $field) {
            if (! array_key_exists($field, $validatedFields)) {
                continue;
            }

            $sensitiveAttributes[$field] = $validatedFields[$field] === null ? null : SensitiveFieldFormatter::format($field, $validatedFields[$field]);
        }

        return $sensitiveAttributes;
    }
}
