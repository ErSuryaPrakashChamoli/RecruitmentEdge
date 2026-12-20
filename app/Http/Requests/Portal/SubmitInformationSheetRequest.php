<?php

namespace App\Http\Requests\Portal;

use App\Filament\Resources\Candidates\Schemas\CandidateForm;
use App\Filament\Support\ProfileOptionLists;
use App\Models\CandidateSource;
use App\Models\RecruitmentRequisition;
use App\Rules\AadhaarNumber;
use App\Rules\MobileNumber;
use App\Services\ClientCurrency;
use App\Services\ClientRegion;
use App\Services\InformationSheets\InformationSheetFields;
use App\Services\InformationSheets\InformationSheetForm;
use App\Services\InformationSheets\MobileVerification;
use App\Services\Metrics\MetricPeriod;
use App\Services\NameCase;
use App\Services\PhoneNumber;
use Closure;
use Illuminate\Contracts\Validation\ValidationRule;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\File;

/**
 * A filled information sheet (portal/form). Dates arrive as their dropdowns and are put together here; error keys are the
 * fields' names on the form, so the page can show each message beside its question. `website` is a honeypot. Of a form
 * sent back for changes only the parts it asks for are read; the rest comes from what the candidate sent before.
 */
class SubmitInformationSheetRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    protected function prepareForValidation(): void
    {
        $day = $this->input('dob');
        $date = is_array($day) && isset($day['y'], $day['m'], $day['d']) && ctype_digit("{$day['y']}{$day['m']}{$day['d']}")
            ? sprintf('%04d-%02d-%02d', $day['y'], $day['m'], $day['d'])
            : null;

        $this->merge([
            'date_of_birth' => $date,
            'aadhaar' => is_scalar($this->input('aadhaar')) ? preg_replace('/[\s\-]+/', '', (string) $this->input('aadhaar')) : null,
            'mobile' => self::mobile($this->input('mobile')),
            'alternate_mobile' => self::mobile($this->input('alternate_mobile')),
            ...$this->names(),
            'email' => is_string($this->input('email')) ? mb_strtolower(trim($this->input('email'))) : null,
            'expected_salary' => self::amount($this->input('expected_salary')),
            'jobs' => array_map(fn (mixed $job): mixed => is_array($job) ? [
                ...$job,
                ...self::words($job, 'company', 'designation'),
                'from' => self::month($job['from'] ?? null),
                'to' => self::month($job['to'] ?? null),
                'salary' => self::amount($job['salary'] ?? null),
            ] : $job, Arr::wrap($this->input('jobs', []))),
            'education' => array_map(fn (mixed $row): mixed => is_array($row) ? [...$row, ...self::words($row, 'institute', ...(ClientRegion::isIndia() ? [] : ['course'])), 'marks' => self::marks($row['marks'] ?? null)] : $row, Arr::wrap($this->input('education', []))),
            'references' => array_map(fn (mixed $reference): mixed => is_array($reference) ? [...$reference, ...self::person($reference), ...self::words($reference, 'company'), 'mobile' => self::mobile($reference['mobile'] ?? null)] : $reference, Arr::wrap($this->input('references', []))),
        ]);
    }

    /**
     * @return array<string, array<int, ValidationRule|string|object>>
     */
    public function rules(): array
    {
        $form = $this->form();

        // Already in, so nothing in it is read any more (InformationSheetController::submit()).
        if ($form->sheet?->isOpen() === false) {
            return ['submission_key' => ['required', 'uuid']];
        }

        $experienced = $this->input('experience') === 'experienced';
        $today = MetricPeriod::now();
        $name = ['string', 'min:2', 'max:255'];
        $pay = 'between:'.implode(',', ClientCurrency::monthlyPayRange());

        $rules = [
            'submission_key' => ['required', 'uuid'],
            'website' => ['prohibited'],
            'full_name' => ['required', ...$name],
            ...(ClientRegion::isIndia() ? ['aadhaar' => ['required', new AadhaarNumber]] : []),
            'mobile' => ['bail', 'required', new MobileNumber, $this->verifiedMobile()],
            'mobile_proof' => ['nullable', 'string', 'max:2000'],
            'alternate_mobile' => ['nullable', new MobileNumber, 'different:mobile'],
            'email' => ['required', 'email', 'max:255'],
            'date_of_birth' => ['required', 'date_format:Y-m-d', 'after:1940-01-01', 'before:'.$today->subYears(15)->toDateString()],
            'marital_status' => ['required', Rule::in(InformationSheetFields::MARITAL_STATUSES)],
            'living_with' => ['required', Rule::in(InformationSheetFields::livingWith())],
            'expected_salary' => ['required', 'integer', $pay],
            'experience' => ['required', Rule::in(['fresher', 'experienced'])],
            'qualification' => ['required', Rule::in(array_keys(InformationSheetFields::qualifications()))],
            'same_address' => ['nullable', 'boolean'],
            'relatives' => ['nullable', 'array', 'max:'.InformationSheetFields::MAX_RELATIVES],
            'relatives.*.relation' => ['required', Rule::in(InformationSheetFields::OTHER_RELATIONS)],
            'relatives.*.name' => ['required', ...$name],
            'relatives.*.occupation' => ['required', Rule::in(InformationSheetFields::OCCUPATIONS)],
            'photo' => ['required', File::types(['jpg', 'jpeg', 'png'])->max(8192)],
            'signature' => ['required', File::types(['png'])->max(1024)],
            'resume' => ['required', File::types(['pdf', 'doc', 'docx'])->max(5120)],
            'privacy_consent' => ['accepted'],
        ];

        if ($form->asksPosition()) {
            $rules['position'] = ['required', Rule::in([...array_keys($form->positions()), InformationSheetFields::OTHER_POSITION])];
            $rules['position_other'] = ['required_if:position,'.InformationSheetFields::OTHER_POSITION, 'nullable', ...$name];
        }

        if ($form->asksSource()) {
            $rules['source'] = ['required', Rule::in(array_keys($form->sources()))];
        }

        if ($experienced) {
            $rules += [
                'notice_period_days' => ['required', Rule::in(array_keys(CandidateForm::NOTICE_PERIODS))],
                'jobs' => ['required', 'array', 'between:1,'.InformationSheetFields::MAX_JOBS],
                'jobs.*.company' => ['required', ...$name],
                'jobs.*.designation' => ['required', ...$name],
                'jobs.*.from' => ['required', 'date_format:Y-m', 'after:1960-01', 'before_or_equal:'.$today->format('Y-m')],
                'jobs.*.current' => ['nullable', 'boolean'],
                'jobs.*.to' => ['exclude_if:jobs.*.current,1', 'required', 'date_format:Y-m', 'before_or_equal:'.$today->format('Y-m'), 'after_or_equal:jobs.*.from'],
                'jobs.*.reason' => ['required', Rule::in(InformationSheetFields::LEAVING_REASONS)],
                'jobs.*.salary' => ['required', 'integer', $pay],
                'references' => ['required', 'array', 'between:1,'.InformationSheetFields::MAX_REFERENCES],
                'references.*.name' => ['required', ...$name],
                'references.*.relationship' => ['required', Rule::in(InformationSheetFields::REFERENCE_RELATIONS)],
                'references.*.company' => ['required', ...$name],
                'references.*.mobile' => ['required', new MobileNumber],
            ];
        }

        foreach (InformationSheetFields::educationRows(is_string($this->input('qualification')) ? $this->input('qualification') : null) as $level) {
            $path = "education.{$level}";
            $rules["{$path}.institute"] = ['required', ...$name];
            $rules["{$path}.year"] = ['required', 'integer', 'between:1960,'.($today->year + 5)];
            // Still studying: there are no marks yet.
            $rules["{$path}.marks"] = match (true) {
                ! ClientRegion::isIndia() => ['nullable', 'string', 'max:32'],
                default => [(int) $this->input("{$path}.year") > $today->year ? 'nullable' : 'required', 'numeric', 'between:1,100'],
            };

            if (InformationSheetFields::asksCourse($level)) {
                $rules["{$path}.course"] = ['required', ...(ClientRegion::isIndia() ? [Rule::in(InformationSheetFields::COURSES[$level])] : $name)];
            }
        }

        foreach (['father', 'mother', ...($this->input('marital_status') === 'Married' ? ['spouse'] : [])] as $relative) {
            $rules["family.{$relative}.name"] = ['required', ...$name];
            $rules["family.{$relative}.occupation"] = ['required', Rule::in(InformationSheetFields::OCCUPATIONS)];
        }

        foreach (['present', ...($this->boolean('same_address') ? [] : ['permanent'])] as $address) {
            $rules["address.{$address}.line"] = ['required', 'string', 'min:5', 'max:255'];
            $rules["address.{$address}.city"] = ['required', ...$name];
            $rules += ClientRegion::isIndia() ? [
                "address.{$address}.state" => ['required', Rule::in(ProfileOptionLists::statesIn(ProfileOptionLists::HOME_COUNTRY))],
                "address.{$address}.pin" => ['required', 'regex:/^[1-9]\d{5}$/'],
            ] : [
                // Not every country has states or postal codes.
                "address.{$address}.state" => ['nullable', 'string', 'max:100'],
                "address.{$address}.pin" => ['nullable', 'regex:/^[A-Za-z0-9 \-]{2,16}$/'],
                "address.{$address}.country" => ['required', Rule::in(array_keys(ClientRegion::countries()))],
            ];
        }

        return array_filter($rules, fn (string $question): bool => $form->asks(InformationSheetFields::partOf(Str::before($question, '.'))), ARRAY_FILTER_USE_KEY);
    }

    /**
     * @return array<string, string>
     */
    public function messages(): array
    {
        return [
            'required' => 'Please fill this in.',
            'required_if' => 'Please fill this in.',
            'in' => 'Please choose one from the list.',
            'min' => 'This looks too short.',
            'max' => 'This is too long.',
            'email' => 'Enter a valid email address, like name@example.com.',
            'address.*.pin.regex' => ClientRegion::isIndia() ? 'The PIN code has 6 digits.' : 'Please check the postal code.',
            'alternate_mobile.different' => 'Enter a number other than your own, or leave this empty.',
            'date_of_birth.*' => 'Please check your date of birth.',
            'expected_salary.*' => InformationSheetFields::PAY_MESSAGE,
            'jobs.*.salary.*' => InformationSheetFields::PAY_MESSAGE,
            'jobs.*.from.*' => 'Please check the start month and year.',
            'jobs.*.to.after_or_equal' => 'The end cannot be before the start.',
            'jobs.*.to.*' => 'Please check the end month and year.',
            '*.*.marks.*' => ClientRegion::isIndia() ? 'Enter your percentage or CGPA, for example 72 or 7.8.' : 'This is too long.',
            'jobs.between' => 'Enter your last '.InformationSheetFields::MAX_JOBS.' employers only.',
            'photo.required' => 'Please take your photo.',
            'photo.*' => 'This photo cannot be used. Please take it again.',
            'signature.*' => 'Please sign in the box.',
            'resume.required' => 'Please add your resume.',
            'resume.*' => 'Choose a PDF or Word file of up to 5 MB.',
            'privacy_consent.accepted' => 'Please tick this box to send the form.',
        ];
    }

    /**
     * The photo, signature and resume that came with the form.
     *
     * @return array<string, UploadedFile>
     */
    public function uploads(): array
    {
        return $this->safe()->only(['photo', 'signature', 'resume']);
    }

    /**
     * The validated answers with the chosen position and source as the records they stand for, and what the candidate sent
     * before for the parts a form sent back does not ask again.
     *
     * @return array<string, mixed>
     */
    public function answers(): array
    {
        $answers = $this->safe()->except(['photo', 'signature', 'resume', 'submission_key', 'website', 'privacy_consent', 'mobile_proof']);
        $form = $this->form();
        $listed = $form->asksPosition() && $answers['position'] !== InformationSheetFields::OTHER_POSITION;
        $kept = $form->isCorrection()
            ? array_filter(InformationSheetFields::answers($form->sheet->details()), fn (string $question): bool => ! $form->asks(InformationSheetFields::partOf($question)), ARRAY_FILTER_USE_KEY)
            : [];
        $requisition = $form->sheet?->requisition ?? ($listed ? RecruitmentRequisition::query()->where('code', $answers['position'])->first() : null);

        return [
            ...$kept,
            ...$answers,
            ...(isset($answers['mobile']) ? ['mobile_verified_at' => $form->mobileVerifiedAt($answers['mobile']) ?? app(MobileVerification::class)->verifiedAt($answers['mobile'], $this->mobileProof())?->toIso8601String()] : []),
            'requisition_id' => $requisition?->id,
            'position_title' => $requisition !== null ? InformationSheetForm::positionLabel($requisition) : ($answers['position_other'] ?? $kept['position_title'] ?? null),
            'source_id' => $form->asksSource() ? CandidateSource::activeByCode($answers['source'])?->id : null,
        ];
    }

    private function form(): InformationSheetForm
    {
        return app(InformationSheetForm::class);
    }

    /**
     * Names as they are written, however they were typed (NameCase).
     *
     * @return array<string, mixed>
     */
    private function names(): array
    {
        $people = fn (mixed $rows): mixed => is_array($rows) ? array_map(fn (mixed $row): mixed => is_array($row) ? [...$row, ...self::person($row)] : $row, $rows) : $rows;
        $address = $this->input('address');

        return [
            ...self::person($this->only('full_name'), 'full_name'),
            ...self::words($this->only('position_other'), 'position_other'),
            ...($this->has('family') ? ['family' => $people($this->input('family'))] : []),
            ...($this->has('relatives') ? ['relatives' => $people($this->input('relatives'))] : []),
            ...(is_array($address) ? ['address' => array_map(fn (mixed $each): mixed => is_array($each) ? [...$each, ...self::words($each, 'line', ...(ClientRegion::isIndia() ? [] : ['state'])), ...self::person($each, 'city')] : $each, $address)] : []),
        ];
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, ?string> those of $fields that hold text
     */
    private static function person(array $values, string ...$fields): array
    {
        return array_map(NameCase::person(...), array_filter(Arr::only($values, $fields ?: ['name']), is_string(...)));
    }

    /**
     * @param  array<string, mixed>  $values
     * @return array<string, ?string> those of $fields that hold text
     */
    private static function words(array $values, string ...$fields): array
    {
        return array_map(NameCase::words(...), array_filter(Arr::only($values, $fields), is_string(...)));
    }

    /**
     * Spaces, dashes and a 0 or the own country's code in front are how people write a number, not part of it.
     */
    private static function mobile(mixed $value): ?string
    {
        return PhoneNumber::stored(is_scalar($value) ? (string) $value : null);
    }

    /**
     * The candidate has shown that this number is theirs, now or on the form they sent before.
     */
    private function verifiedMobile(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail): void {
            if ($this->form()->mobileVerifiedAt((string) $value) === null && ! app(MobileVerification::class)->accepts((string) $value, $this->mobileProof())) {
                $fail(MobileVerification::MESSAGE);
            }
        };
    }

    private function mobileProof(): ?string
    {
        return is_string($this->input('mobile_proof')) ? $this->input('mobile_proof') : null;
    }

    private static function amount(mixed $value): ?string
    {
        $amount = str_ireplace(ClientCurrency::code(), '', is_scalar($value) ? (string) $value : '');
        $amount = preg_replace('/[\p{Sc},\s]/u', '', $amount) ?? '';

        return $amount === '' ? null : $amount;
    }

    /**
     * "72 %" and "7.8 CGPA" are how people write their marks.
     */
    private static function marks(mixed $value): ?string
    {
        $marks = is_scalar($value) ? trim((string) $value) : '';
        $marks = ClientRegion::isIndia() ? trim(str_ireplace(['%', 'cgpa'], '', $marks)) : $marks;

        return $marks === '' ? null : $marks;
    }

    private static function month(mixed $value): ?string
    {
        return is_array($value) && is_numeric($value['y'] ?? null) && is_numeric($value['m'] ?? null) ? sprintf('%04d-%02d', $value['y'], $value['m']) : null;
    }
}
