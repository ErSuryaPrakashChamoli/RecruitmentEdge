{{-- The pages and records the person opened last (App\Filament\Support\RecentPages), at the end of the menu. --}}
@if ($pages !== [])
    <div class="re-recent" role="group" aria-labelledby="re-recent-caption">
        <p id="re-recent-caption" class="re-recent-caption">Recent</p>

        <ul>
            @foreach ($pages as $page)
                <li>
                    <a href="{{ $page['url'] }}" class="re-recent-item" title="{{ $page['label'] }}">
                        <span class="re-recent-label">{{ $page['label'] }}</span>
                    </a>
                </li>
            @endforeach
        </ul>
    </div>
@endif
