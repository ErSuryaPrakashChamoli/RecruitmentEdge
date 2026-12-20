{{--
    The information form as the candidate filled it in, laid out like the paper sheet it replaces: on the form's own page
    and on the candidate's.
    $sheet: App\Models\CandidateInformationSheet, filled in.
--}}
@php
    use App\Filament\Actions\OpenFileAction;
    use App\Filament\Resources\Candidates\Schemas\CandidateForm;
    use App\Services\ClientCurrency;
    use App\Services\ClientRegion;
    use App\Services\InformationSheets\InformationSheetFields as Fields;
    use App\Services\Metrics\MetricPeriod;
    use Illuminate\Support\Carbon;

    $details = $sheet->details();
    $personal = $details['personal'];
    $address = Fields::addressLine(...);

    $facts = [
        (ClientRegion::isIndia() ? 'Name (as per Aadhaar)' : 'Name (as per ID)') => $personal['full_name'],
        ...(ClientRegion::isIndia() ? ['Aadhaar number' => filled($personal['aadhaar'] ?? null) ? Fields::aadhaarLabel($personal['aadhaar']) : 'Not given'] : []),
        'Position applied for' => $details['job']['position'],
        'Expected salary' => ClientCurrency::format($details['job']['expected_salary'], 0).' a month',
        'Date of birth' => Carbon::parse($personal['date_of_birth'])->format('j M Y').' ('.(int) Carbon::parse($personal['date_of_birth'])->diffInYears($sheet->submitted_at).' years)',
        'Mobile number' => $personal['mobile'].(filled($personal['mobile_verified_at'] ?? null)
            ? ' (verified by code on '.Carbon::parse($personal['mobile_verified_at'])->setTimezone(MetricPeriod::timezone())->format('j M Y').')'
            : ' (not verified by code)'),
        'Alternate number' => $personal['alternate_mobile'],
        'Email' => $personal['email'],
        'Marital status' => $personal['marital_status'],
        'Lives with' => $personal['living_with'],
        'Experience' => $details['is_fresher'] ? 'Fresher' : Fields::monthsLabel(Fields::totalMonths($details['employment'])),
        'Notice period' => $details['is_fresher'] ? null : (CandidateForm::NOTICE_PERIODS[$details['notice_period_days']] ?? $details['notice_period_days'].' days'),
        'Present address' => $address($details['address']['present']),
        'Permanent address' => $details['address']['permanent'] === $details['address']['present'] ? 'Same as present address' : $address($details['address']['permanent']),
    ];

    $tables = array_filter([
        'Employment' => $details['is_fresher'] ? null : [
            ['Company', 'From', 'To', 'Months', 'Designation', 'Reason for leaving', 'Monthly salary'],
            array_map(fn (array $job): array => [$job['company'], Fields::monthLabel($job['from']), Fields::monthLabel($job['to']), Fields::months($job['from'], $job['to'] ?? $sheet->submitted_at->setTimezone(MetricPeriod::timezone())->format('Y-m')), $job['designation'], $job['reason'], ClientCurrency::format($job['salary'], 0)], $details['employment']),
        ],
        'Professional references' => $details['references'] === [] ? null : [
            ['Name', 'Relationship', 'Company', 'Contact number'],
            array_map(fn (array $reference): array => [$reference['name'], $reference['relationship'], $reference['company'], $reference['mobile']], $details['references']),
        ],
        'Education' => $details['education'] === [] ? null : [
            ['Qualification', 'Course', 'School or college', 'Marks', 'Year'],
            array_map(fn (array $row): array => [Fields::label($row['level']), $row['course'] ?? '—', $row['institute'], Fields::marksLabel($row['marks']), $row['year']], $details['education']),
        ],
        'Family' => [
            ['Relation', 'Name', 'Occupation'],
            array_map(fn (array $relative): array => [$relative['relation'], $relative['name'], $relative['occupation']], $details['family']),
        ],
    ]);
@endphp

<div class="re-sheet">
    <div class="re-sheet-head">
        <dl class="re-sheet-facts">
            @foreach (array_filter($facts, filled(...)) as $label => $value)
                <div><dt>{{ $label }}</dt><dd>{{ $value }}</dd></div>
            @endforeach
        </dl>
        <img src="{{ OpenFileAction::url($sheet->photo_path) }}" alt="Photo of {{ $personal['full_name'] }}" class="re-sheet-photo">
    </div>

    @foreach ($tables as $heading => [$columns, $rows])
        <section>
            <h4>{{ $heading }}</h4>
            <div class="re-sheet-scroll">
                <table>
                    <thead><tr>@foreach ($columns as $column)<th scope="col">{{ $column }}</th>@endforeach</tr></thead>
                    <tbody>
                        @foreach ($rows as $row)
                            <tr>@foreach ($row as $cell)<td>{{ $cell }}</td>@endforeach</tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
        </section>
    @endforeach

    <div class="re-sheet-foot">
        <figure>
            <img src="{{ OpenFileAction::url($sheet->signature_path) }}" alt="Signature of {{ $personal['full_name'] }}" class="re-sheet-signature">
            <figcaption>Signed on {{ $sheet->submitted_at->setTimezone(MetricPeriod::timezone())->format('j M Y, g:i a') }}</figcaption>
        </figure>
        @if ($sheet->resume_path !== null)
            <a href="{{ OpenFileAction::url($sheet->resume_path) }}" target="_blank" rel="noopener" class="re-chip-link"><x-filament::icon icon="heroicon-m-document-text" class="size-4" />Resume</a>
        @endif
    </div>
</div>
