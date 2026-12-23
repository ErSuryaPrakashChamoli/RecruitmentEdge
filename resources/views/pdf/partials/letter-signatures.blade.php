{{-- Styles are inline: the block also stands inside letters whose style sheet is the company's own. --}}
@php($columns = max(2, count($rows[0])))
@foreach ($rows as $people)
    <table style="width: 100%; border-collapse: collapse; margin: 18px 0 0; page-break-inside: avoid;">
        <tr>
            @foreach ($people as $side)
                @php([$width, $height] = $side['picture'] !== null ? \App\Services\SignaturePicture::sizeInLetter($side['picture']) : [0, 0])
                <td style="width: {{ intdiv(100, $columns) }}%; border: 0; padding: 0 10px 0 0; vertical-align: top; text-align: left;">
                    <p style="font-weight: bold; margin: 0;">{{ $side['title'] }}</p>
                    <div style="height: 48px; padding-top: 4px;">
                        @if ($side['picture'] !== null)
                            <img src="data:image/png;base64,{{ base64_encode((string) file_get_contents($side['picture'])) }}" alt="Signature of {{ $side['fields']['Name'] }}" style="width: {{ $width }}px; height: {{ $height }}px; margin-top: {{ 48 - $height }}px;">
                        @elseif (isset($side['mark']))
                            {{-- Where the candidate's signature goes once they sign (OfferLetterRenderer::withCandidate()). --}}
                            {{ $side['mark'] }}
                        @endif
                    </div>
                    <p style="border-top: 1px solid #1f2937; width: 170px; margin: 0; padding: 4px 0 0; font-weight: bold;">{{ $side['line'] }}</p>
                    @foreach ($side['fields'] as $label => $value)
                        <p style="margin: 0;">{{ $label }}: {{ $value }}</p>
                    @endforeach
                </td>
            @endforeach
            @for ($empty = count($people); $empty < $columns; $empty++)
                <td style="border: 0;"></td>
            @endfor
        </tr>
    </table>
@endforeach
