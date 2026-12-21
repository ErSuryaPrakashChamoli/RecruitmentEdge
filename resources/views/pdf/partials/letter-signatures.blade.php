{{-- Styles are inline: the block also stands inside letters whose style sheet is the company's own. --}}
<table style="width: 100%; border-collapse: collapse; margin: 18px 0 0; page-break-inside: avoid;">
    <tr>
        @foreach ($signatures as $side)
            <td style="width: 50%; border: 0; padding: 0 12px 0 0; vertical-align: top; text-align: left;">
                <p style="font-weight: bold; margin: 0 0 38px;">{{ $side['title'] }}</p>
                <p style="border-top: 1px solid #1f2937; width: 170px; margin: 0; padding: 4px 0 0; font-weight: bold;">{{ $side['line'] }}</p>
                @foreach ($side['fields'] as $label => $value)
                    <p style="margin: 0;">{{ $label }}: {{ $value }}</p>
                @endforeach
            </td>
        @endforeach
    </tr>
</table>
