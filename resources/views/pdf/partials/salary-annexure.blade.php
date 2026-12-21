@use('App\Services\Salary\SalaryBreakupLines')
@use('App\Services\Salary\WordSalaryLetter')
<div style="page-break-before: always;">
    <p style="font-size: 14px; font-weight: bold; margin: 0 0 10px;">{{ WordSalaryLetter::TITLE }}</p>
    @include('pdf.partials.salary-breakup', ['breakup' => $breakup])
    @foreach (SalaryBreakupLines::notes($breakup) as $note)
        <p style="color: #6b7280; font-size: 10px; margin: 0 0 4px;">{{ $note }}</p>
    @endforeach
</div>
