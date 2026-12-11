<?php

namespace App\Http\Requests;

use App\Models\StatutoryTableVersion;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class StoreStatutoryTableVersionRequest extends FormRequest
{
    public const OVERLAP_MESSAGE = 'The dates overlap another version of this agency.';

    private const SOURCE_CIRCULAR_MAX = 255;

    /**
     * Determine if the user is authorized to make this request.
     */
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, array<mixed>|string>
     */
    public static function buildHeaderRules(): array
    {
        return [
            'effective_from' => ['bail', 'required', 'date_format:Y-m-d'],
            'effective_to' => ['bail', 'nullable', 'date_format:Y-m-d', 'after_or_equal:effective_from'],
            'source_circular' => ['required', 'string', 'max:'.self::SOURCE_CIRCULAR_MAX],
        ];
    }

    /**
     * Get the validation rules that apply to the request.
     *
     * @return array<string, ValidationRule|array<mixed>|string>
     */
    public function rules(): array
    {
        return [
            'copy_from_version_id' => StoreSectionRequest::buildIdRules('required', StatutoryTableVersion::class),
            ...self::buildHeaderRules(),
        ];
    }

    /**
     * Get the "after" validation callables for the request.
     */
    public function after(): array
    {
        return [
            fn (Validator $validator) => $this->rejectOverlap($validator),
        ];
    }

    public function findSourceVersion(): StatutoryTableVersion
    {
        return StatutoryTableVersion::findOrFail((int) $this->input('copy_from_version_id'));
    }

    public function buildCandidateVersion(): StatutoryTableVersion
    {
        $candidateVersion = new StatutoryTableVersion($this->buildHeaderAttributes());

        return $candidateVersion->forceFill(['agency' => $this->findSourceVersion()->agency]);
    }

    /**
     * @return array<string, mixed> the header columns; an optional date left out of the body is cleared
     */
    public function buildHeaderAttributes(): array
    {
        return [
            'effective_from' => $this->input('effective_from'),
            'effective_to' => $this->input('effective_to') ?: null,
            'source_circular' => $this->input('source_circular'),
        ];
    }

    private function rejectOverlap(Validator $validator): void
    {
        if ($validator->errors()->isNotEmpty() || $this->buildCandidateVersion()->findOverlappingVersion() === null) {
            return;
        }

        $validator->errors()->add('effective_from', self::OVERLAP_MESSAGE);
    }
}
