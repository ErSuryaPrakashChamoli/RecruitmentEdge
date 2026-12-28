<?php

namespace App\Http\Requests\Portal;

use App\Enums\DocumentType;
use App\Services\CandidatePortalService;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\File;

class UploadDocumentRequest extends FormRequest
{
    public const int MAX_KILOBYTES = 5120;

    /** Files sent at once: the two sides of a card, a few mark sheets. */
    public const int MAX_FILES = 5;

    public function authorize(): bool
    {
        return $this->user('candidate') !== null;
    }

    /**
     * @return array<string, mixed>
     */
    public function rules(): array
    {
        $file = File::types(['pdf', 'jpg', 'jpeg', 'png', 'doc', 'docx'])->max(self::MAX_KILOBYTES);

        return [
            'document_type' => ['required', Rule::in(array_map(fn (DocumentType $t) => $t->value, CandidatePortalService::UPLOADABLE_DOCUMENT_TYPES))],
            'file' => ['required_without:files', $file],
            'files' => ['required_without:file', 'array', 'max:'.self::MAX_FILES],
            'files.*' => [$file],
        ];
    }

    /**
     * @return array<string, string>
     */
    public function attributes(): array
    {
        return ['files.*' => 'file', 'files' => 'file'];
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return ['document_type.required' => 'Choose what the document is.', 'files.required_without' => 'Choose a file.', 'file.required_without' => 'Choose a file.'];
    }

    /**
     * @return list<UploadedFile>
     */
    public function uploads(): array
    {
        return array_values(array_filter([$this->file('file'), ...(array) $this->file('files')]));
    }
}
