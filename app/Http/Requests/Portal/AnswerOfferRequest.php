<?php

namespace App\Http\Requests\Portal;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Access to the offer itself is checked by OfferController (the signed link); this only validates the payload.
 */
class AnswerOfferRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        return [
            'answer' => ['required', 'string', 'in:accept,decline'],
            'agree' => ['exclude_unless:answer,accept', 'accepted'],
            'comment' => ['exclude_unless:answer,decline', 'nullable', 'string', 'max:500'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['agree.accepted' => 'Please tick the box to say you have read the offer and accept it.'];
    }
}
