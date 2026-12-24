<?php

namespace App\Http\Requests;

use App\Support\SensitiveFieldFormatter;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class UpdateEmployerProfileRequest extends FormRequest
{
    public const TIN_MESSAGE = 'The TIN must have 9 digits.';

    public const BRANCH_CODE_MESSAGE = 'The branch code must have 3 or 5 digits.';

    public const RDO_CODE_MESSAGE = 'The RDO code must be 2 or 3 digits with an optional letter.';

    public const SSS_EMPLOYER_NO_MESSAGE = 'The SSS employer number must have 10 digits.';

    public const PHILHEALTH_PEN_MESSAGE = 'The PhilHealth employer number must have 12 digits.';

    public const PAGIBIG_EMPLOYER_ID_MESSAGE = 'The Pag-IBIG employer ID must have 12 digits.';

    public const ZIP_CODE_MESSAGE = 'The ZIP code must have 4 digits.';

    // spaces and dashes are typed freely and stripped before the digit check
    public const NUMBER_FIELDS = ['zip_code', 'tin', 'branch_code', 'sss_employer_no', 'philhealth_pen', 'pagibig_employer_id'];

    // the stored form of each number: the digits grouped the way the employee ids are
    public const FORMAT_FIELDS = [
        'tin' => 'tin',
        'sss_employer_no' => 'sss_no',
        'philhealth_pen' => 'philhealth_no',
        'pagibig_employer_id' => 'pagibig_mid',
    ];

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $normalizedFields = [];

        foreach (self::NUMBER_FIELDS as $field) {
            $fieldValue = $this->input($field);

            if (is_string($fieldValue)) {
                $normalizedFields[$field] = str_replace([' ', SensitiveFieldFormatter::SEPARATOR], '', $fieldValue);
            }
        }

        $rdoCode = $this->input('rdo_code');

        if (is_string($rdoCode)) {
            $normalizedFields['rdo_code'] = strtoupper(trim($rdoCode));
        }

        $this->merge($normalizedFields);
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'registered_name' => ['required', 'string', 'max:150'],
            'address' => ['required', 'string', 'max:255'],
            'zip_code' => ['nullable', 'string', 'regex:/\A[0-9]{4}\z/'],
            'tin' => ['required', 'string', 'regex:/\A[0-9]{9}\z/'],
            'branch_code' => ['required', 'string', 'regex:/\A([0-9]{3}|[0-9]{5})\z/'],
            'rdo_code' => ['required', 'string', 'regex:/\A[0-9]{2,3}[A-Z]?\z/'],
            'sss_employer_no' => ['required', 'string', 'regex:/\A[0-9]{10}\z/'],
            'philhealth_pen' => ['required', 'string', 'regex:/\A[0-9]{12}\z/'],
            'pagibig_employer_id' => ['required', 'string', 'regex:/\A[0-9]{12}\z/'],
            'signatory_name' => ['required', 'string', 'max:150'],
            'signatory_title' => ['required', 'string', 'max:100'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'zip_code.regex' => self::ZIP_CODE_MESSAGE,
            'tin.regex' => self::TIN_MESSAGE,
            'branch_code.regex' => self::BRANCH_CODE_MESSAGE,
            'rdo_code.regex' => self::RDO_CODE_MESSAGE,
            'sss_employer_no.regex' => self::SSS_EMPLOYER_NO_MESSAGE,
            'philhealth_pen.regex' => self::PHILHEALTH_PEN_MESSAGE,
            'pagibig_employer_id.regex' => self::PAGIBIG_EMPLOYER_ID_MESSAGE,
        ];
    }

    /** @return array<string, mixed> the profile columns, the numbers grouped for display */
    public function buildProfileAttributes(): array
    {
        $profileAttributes = $this->validated();

        foreach (self::FORMAT_FIELDS as $field => $formatKey) {
            $profileAttributes[$field] = SensitiveFieldFormatter::format($formatKey, $profileAttributes[$field]);
        }

        return $profileAttributes;
    }
}
