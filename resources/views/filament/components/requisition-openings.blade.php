{{--
    Who takes up the openings of one requisition, for every recruiter who works on it. $record: the requisition
--}}
@php
    $summary = app(\App\Services\Openings\RequisitionOpenings::class)->summary($record);
    $rows = \App\Filament\Support\OpeningPlaces::rows($record);
@endphp

<div class="re-sheet">
    <dl class="re-sheet-facts">
        <div>
            <dt>Openings</dt>
            <dd>{{ $summary->openings }}</dd>
        </div>
        <div>
            <dt>Taken</dt>
            <dd>{{ $summary->taken() }}</dd>
        </div>
        <div>
            <dt>Free</dt>
            <dd>
                <x-filament::badge :color="$summary->tooMany() > 0 ? 'danger' : ($summary->free() > 0 ? 'success' : 'warning')" size="sm">
                    {{ $summary->tooMany() > 0 ? $summary->tooMany().' too many' : $summary->free() }}
                </x-filament::badge>
            </dd>
        </div>
    </dl>

    @if ($rows === [])
        <p class="re-work-soft">Nobody is selected yet. A candidate takes up an opening from the moment they are selected.</p>
    @else
        <div class="re-sheet-scroll">
            <table>
                <thead>
                    <tr>
                        <th scope="col">Recruiter</th>
                        <th scope="col">Candidate</th>
                        <th scope="col">How far</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach ($rows as $row)
                        <tr>
                            <td>{{ $row['recruiter'] }}</td>
                            <td>
                                @if ($row['url'])
                                    <x-filament::link :href="$row['url']">{{ $row['candidate'] ?? 'Open application' }}</x-filament::link>
                                @else
                                    <span class="re-work-soft">A colleague's candidate</span>
                                @endif
                            </td>
                            <td><x-filament::badge :color="$row['step']->color()" size="sm">{{ $row['step']->label() }}</x-filament::badge></td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
</div>
