{{-- Customer names as editors typed them (with each customer's permission); nothing shows while the list is empty. --}}
@php
    $names = array_values(array_filter(array_map(fn ($name) => is_array($name) ? trim((string) ($name['name'] ?? '')) : '', (array) ($d['names'] ?? []))));
@endphp
@if ($names !== [])
    <section class="ps-section is-slim">
        <div class="ps-wrap ps-logos">
            @if (filled($d['heading'] ?? null))<p>{{ $d['heading'] }}</p>@endif
            <ul>@foreach ($names as $name)<li>{{ $name }}</li>@endforeach</ul>
        </div>
    </section>
@endif
