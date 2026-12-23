@use('App\Models\ConsultantCategory')
{{-- Styles are inline: the table also stands inside letters whose style sheet is the company's own. --}}
<table style="width: 100%; border-collapse: collapse; margin: 6px 0 10px; font-size: 10px; line-height: 1.3;">
    <thead>
        <tr>
            @foreach (ConsultantCategory::LETTER_COLUMNS as $column)
                <th style="text-align: left; width: {{ [22, 26, 28, 24][$loop->index] }}%; padding: 5px 7px; border: 1px solid #94a3b8; background: #12294b; color: #ffffff; font-weight: bold;">{{ $column }}</th>
            @endforeach
        </tr>
    </thead>
    <tbody>
        @forelse ($rows as $row)
            <tr>
                @foreach ($row as $text)
                    <td style="text-align: left; padding: 4px 7px; border: 1px solid #94a3b8; vertical-align: top;">{{ $text }}</td>
                @endforeach
            </tr>
        @empty
            <tr>
                <td colspan="4" style="padding: 4px 7px; border: 1px solid #94a3b8; color: #475569;">{{ ConsultantCategory::NONE_YET }}</td>
            </tr>
        @endforelse
    </tbody>
</table>
