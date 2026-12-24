{{-- The offer letter placeholder guide as a PDF. $kinds and $rules: OfferLetterPlaceholderGuide; $company: the client's name --}}
<!DOCTYPE html>
<html>
<head>
    <meta charset="utf-8">
    <title>Offer letter placeholders</title>
    <style>
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 11px; color: #1f2937; }
        h1 { font-size: 18px; margin: 0; }
        h2 { font-size: 14px; margin: 22px 0 2px; }
        h3 { font-size: 12px; margin: 14px 0 6px; }
        .muted { color: #6b7280; }
        .subtitle { margin: 2px 0 12px; }
        ul { margin: 4px 0 8px; padding-left: 16px; }
        li { margin-bottom: 3px; }
        table { width: 100%; border-collapse: collapse; }
        tr { page-break-inside: avoid; }
        th, td { text-align: left; vertical-align: top; padding: 5px 6px; border-bottom: 1px solid #e5e7eb; }
        th { background: #f3f4f6; font-weight: bold; }
        .tag { font-family: 'DejaVu Sans Mono', monospace; font-size: 10.5px; white-space: nowrap; }
        .note { display: block; font-size: 9.5px; color: #6b7280; margin-top: 2px; }
        .group { page-break-inside: avoid; }
        .group-note { margin: -2px 0 6px; font-size: 10px; }
    </style>
</head>
<body>
    <h1>Offer letter placeholders</h1>
    <p class="subtitle muted">{{ $company }} · {{ \App\Services\Metrics\MetricPeriod::now()->format('d M Y') }}</p>

    <ul>
        @foreach ($rules as $rule)
            <li>{{ $rule }}</li>
        @endforeach
    </ul>

    @foreach ($kinds as $kind)
        <h2>{{ $kind['title'] }}</h2>
        <p class="muted" style="margin: 0;">{{ $kind['summary'] }}</p>
        <ul>
            @foreach ($kind['rules'] as $rule)
                <li>{{ $rule }}</li>
            @endforeach
        </ul>

        @foreach ($kind['groups'] as $group)
            <div class="group">
            @if ($kind['key'] === \App\Services\OfferLetterPlaceholderGuide::WORDS)
                <h3>{{ $group['title'] }}</h3>
            @endif
            @if ($group['note'] !== null)
                <p class="muted group-note">{{ $group['note'] }}</p>
            @endif
            <table>
                <thead>
                    <tr><th style="width: 32%;">Placeholder</th><th style="width: 40%;">Fills in</th><th>Example</th></tr>
                </thead>
                <tbody>
                    @foreach ($group['placeholders'] as $placeholder)
                        <tr>
                            <td class="tag">{{ $placeholder['syntax'] }}</td>
                            <td>
                                {{ $placeholder['label'] }}
                                @if ($placeholder['note'] !== null)
                                    <span class="note">{{ $placeholder['note'] }}</span>
                                @endif
                            </td>
                            <td>{{ $placeholder['example'] }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
            </div>
        @endforeach
    @endforeach
</body>
</html>
