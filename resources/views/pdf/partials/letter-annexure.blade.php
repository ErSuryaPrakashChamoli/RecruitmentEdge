@use('App\Services\Salary\SalaryAnnexure')
{{-- Styles are inline: the page also stands inside letters whose style sheet is the company's own. --}}
<div style="page-break-before: always;">
    <h2 style="text-align: center; font-size: 17px; margin: 0 0 8px;">{{ SalaryAnnexure::TITLE }}</h2>
    <p style="font-size: 11px; margin: 0 0 8px;">{!! implode(' &nbsp;|&nbsp; ', array_map(e(...), $annexure->about)) !!}</p>
    <table style="width: 100%; border-collapse: collapse; margin: 0 0 10px; font-size: 10px; line-height: 1.3;">
        <thead>
            <tr>
                @foreach (SalaryAnnexure::columns() as $column)
                    <th style="text-align: {{ in_array($loop->index, [1, 2], true) ? 'right' : 'left' }}; width: {{ [34, 17, 17, 32][$loop->index] }}%; padding: 5px 7px; border: 1px solid #94a3b8; background: #12294b; color: #ffffff; font-weight: bold;">{{ $column }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @foreach ($annexure->rows as $row)
                @if ($row['kind'] === SalaryAnnexure::HEADING)
                    <tr>
                        <td colspan="4" style="padding: 6px 7px 3px; border: 1px solid #94a3b8; color: #475569; font-size: 9px;">{{ $row['label'] }}</td>
                    </tr>
                @else
                    @php($cell = 'padding: 4px 7px; border: 1px solid #94a3b8; vertical-align: top;'.($row['kind'] === SalaryAnnexure::TOTAL ? ' font-weight: bold; background: #e8edf5; color: #1f2937;' : ''))
                    <tr>
                        <td style="text-align: left; {{ $cell }}">{{ $row['label'] }}</td>
                        <td style="text-align: right; white-space: nowrap; {{ $cell }}">{{ $row['monthly'] }}</td>
                        <td style="text-align: right; white-space: nowrap; {{ $cell }}">{{ $row['yearly'] }}</td>
                        <td style="text-align: left; font-size: 9px; {{ $cell }}">{{ $row['remark'] }}</td>
                    </tr>
                @endif
            @endforeach
        </tbody>
    </table>
    @foreach ($annexure->notes as $note)
        <p style="color: #475569; font-size: 10px; margin: 0 0 4px;">{{ $note }}</p>
    @endforeach
</div>
