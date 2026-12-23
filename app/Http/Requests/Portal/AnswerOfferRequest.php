<?php

namespace App\Http\Requests\Portal;

use Illuminate\Foundation\Http\FormRequest;

/**
 * Access to the offer itself is checked by OfferController (the signed link); this only validates the payload. To accept,
 * the candidate ticks the consent and sends the signature they drew, as a PNG in a data URL (offer-signature.js).
 */
class AnswerOfferRequest extends FormRequest
{
    /** A drawn signature is far smaller; the picture is checked again when it is read (SignaturePicture). */
    private const int SIGNATURE_MAX_BYTES = 1024 * 1024;

    private const string SIGNATURE_PREFIX = 'data:image/png;base64,';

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
            'signature' => ['exclude_unless:answer,accept', 'required', 'string', 'starts_with:'.self::SIGNATURE_PREFIX, 'max:'.(int) ceil(self::SIGNATURE_MAX_BYTES * 4 / 3 + strlen(self::SIGNATURE_PREFIX))],
            'comment' => ['exclude_unless:answer,decline', 'nullable', 'string', 'max:500'],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'agree.accepted' => 'Please tick the box to say you agree to the terms of the offer.',
            'signature.*' => 'Please sign in the box.',
        ];
    }

    /**
     * The signature as a file, for the caller to delete; null when it is not a picture at all.
     */
    public function signatureFile(): ?string
    {
        $picture = base64_decode(substr((string) $this->validated('signature'), strlen(self::SIGNATURE_PREFIX)), true);

        if ($picture === false || $picture === '') {
            return null;
        }

        $file = (string) tempnam(sys_get_temp_dir(), 'offer-signature-');
        file_put_contents($file, $picture);

        return $file;
    }
}
