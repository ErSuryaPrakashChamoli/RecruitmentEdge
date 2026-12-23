<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Offer Letter &mdash; {{ $offer->offer_code }}</title>
    <style>
        body { font-family: sans-serif, 'DejaVu Sans'; font-size: 12px; color: #1f2937; line-height: 1.5; }
        h1 { font-size: 20px; margin: 0 0 8px; }
        h2 { font-size: 16px; margin: 16px 0 6px; }
        h3 { font-size: 13px; margin: 14px 0 6px; }
        p { margin: 0 0 8px; }
        ul, ol { margin: 0 0 8px; padding-left: 18px; }
        blockquote { border-left: 3px solid #e5e7eb; margin: 0 0 8px; padding-left: 10px; color: #4b5563; }
        hr { border: 0; border-top: 1px solid #e5e7eb; margin: 12px 0; }
        table { width: 100%; border-collapse: collapse; margin: 0 0 10px; }
        th, td { text-align: left; padding: 6px 8px; border: 1px solid #e5e7eb; }
        @if ($letterhead)
            @page { margin: 74px 58px 58px; }
            body { font-family: serif, 'DejaVu Serif'; font-size: 12.5px; line-height: 1.3; }
            p { margin: 0 0 6px; }
            h1, h2, h3 { color: #12294b; page-break-after: avoid; }
            h1 { font-size: 23px; margin: 0 0 6px; }
            h2, h3 { font-family: sans-serif, 'DejaVu Sans'; }
            h3 { margin: 11px 0 4px; }
            li p, th p, td p { margin: 0; }
            tr { page-break-inside: avoid; }
            th, td { padding: 3px 7px; border-color: #94a3b8; vertical-align: top; }
            th { background: #f1f4f9; color: #12294b; width: 50%; }
            tr.headings th { background: #12294b; color: #ffffff; width: auto; }
            table.facts td { border: 0; background: #f1f4f9; }
            .page-header { position: fixed; top: -44px; left: 0; right: 0; padding-bottom: 7px; border-bottom: 1px solid #c9a24b; text-align: right; font-size: 11px; font-weight: bold; color: #12294b; text-transform: uppercase; }
            .page-header.with-logo { top: -54px; }
            .page-header table { margin: 0; }
            .page-header td { border: 0; padding: 0; background: none; vertical-align: bottom; }
            .page-footer { position: fixed; bottom: -32px; left: 0; right: 0; text-align: center; font-size: 9px; color: #6b7280; }
        @endif
    </style>
</head>
<body>
    @if (filled($watermark ?? null))
        {!! \App\Services\LetterWatermark::html($watermark) !!}
    @endif
    @if ($letterhead)
        @if (filled($logo ?? null))
            <div class="page-header with-logo">
                <table>
                    <tr>
                        <td style="text-align: left;">{!! \App\Services\LetterLogo::html($logo, 36) !!}</td>
                        <td style="text-align: right;">{{ \App\Services\Branding::tenantLegalName() }}</td>
                    </tr>
                </table>
            </div>
        @else
            <div class="page-header">{{ \App\Services\Branding::tenantLegalName() }}</div>
        @endif
        <div class="page-footer">{{ $footer }}</div>
    @endif
    {{-- Sanitized by RichContentRenderer::toHtml() in OfferLetterRenderer. --}}
    {!! $bodyHtml !!}
</body>
</html>
