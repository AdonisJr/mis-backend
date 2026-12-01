<?php

namespace App\Http\Requests;

use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;

class StorePushTokenRequest extends FormRequest
{
    public const EXPO_TOKEN_PATTERN = '/\AExpo(?:nent)?PushToken\[[^\[\]\s]+\]\z/';

    public const TOKEN_FORMAT_MESSAGE = 'The token must be an Expo push token.';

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
            'token' => ['bail', 'required', 'string', 'max:255', 'regex:'.self::EXPO_TOKEN_PATTERN],
            'device_name' => ['required', 'string', 'max:255'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['token.regex' => self::TOKEN_FORMAT_MESSAGE];
    }
}
