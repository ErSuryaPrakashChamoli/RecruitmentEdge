@use('App\Services\Salary\SalaryBreakupLines')
{{-- Styles are inline: the table also stands inside letters whose style sheet is the company's own. --}}
<table style="width: 100%; border-collapse: collapse; margin: 0 0 10px; font-size: 11px;">
    <thead>
        <tr>
            <th style="text-align: left; width: 60%; padding: 5px 8px; border: 1px solid #d1d5db; background: #f3f4f6; color: #1f2937; font-weight: bold;">Component</th>
            <th style="text-align: right; width: 20%; padding: 5px 8px; border: 1px solid #d1d5db; background: #f3f4f6; color: #1f2937; font-weight: bold;">Per month</th>
            <th style="text-align: right; width: 20%; padding: 5px 8px; border: 1px solid #d1d5db; background: #f3f4f6; color: #1f2937; font-weight: bold;">Per year</th>
        </tr>
    </thead>
    <tbody>
        @foreach (SalaryBreakupLines::of($breakup, forCandidate: true) as $line)
            @if ($line['kind'] === SalaryBreakupLines::HEADING)
                <tr>
                    <td colspan="3" style="padding: 7px 8px 4px; border: 1px solid #d1d5db; color: #6b7280; font-size: 10px;">{{ $line['label'] }}</td>
                </tr>
            @else
                @php
                    $cell = 'padding: 5px 8px; border: 1px solid #d1d5db; vertical-align: top;'
                        .($line['kind'] !== SalaryBreakupLines::AMOUNT ? ' font-weight: bold;' : '')
                        .($line['kind'] === SalaryBreakupLines::RESULT ? ' background: #f3f4f6;' : '');
                @endphp
                <tr>
                    <td style="text-align: left; {{ $cell }}">{{ $line['label'] }}@if ($line['note'])<br><span style="color: #6b7280; font-size: 9px;">{{ $line['note'] }}</span>@endif</td>
                    <td style="text-align: right; white-space: nowrap; {{ $cell }}">{{ $line['monthly'] }}</td>
                    <td style="text-align: right; white-space: nowrap; {{ $cell }}">{{ $line['yearly'] }}</td>
                </tr>
            @endif
        @endforeach
    </tbody>
</table>
