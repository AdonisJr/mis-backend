<?php

namespace App\Http\Requests;

use App\Http\Requests\Concerns\NormalisesRfid;
use App\Models\Employee;
use App\Support\RfidCardRegistry;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Validator;

class UpdateEmployeeRfidRequest extends FormRequest
{
    use NormalisesRfid;

    public const CARD_TAKEN_MESSAGE = 'This card is already assigned to employee %s %s (%s).';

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
        return ['rfid' => $this->buildRfidRules()];
    }

    /**
     * @return array<int, callable>
     */
    public function after(): array
    {
        return [fn (Validator $validator) => $this->rejectTakenCard($validator)];
    }

    public static function buildCardTakenMessage(Employee $cardHolder): string
    {
        return sprintf(self::CARD_TAKEN_MESSAGE, $cardHolder->first_name, $cardHolder->last_name, $cardHolder->employee_no);
    }

    private function rejectTakenCard(Validator $validator): void
    {
        if ($validator->errors()->isNotEmpty()) {
            return;
        }

        $takenMessage = (new RfidCardRegistry($this->input('rfid')))->findTakenMessage(Employee::class, (int) $this->route('id'));

        if ($takenMessage !== null) {
            $validator->errors()->add('rfid', $takenMessage);
        }
    }
}
