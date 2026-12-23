@props(['name', 'subtitle' => null, 'photo' => null])
<div class="flex items-center gap-2 py-0.5">
    @if ($photo)
        <img src="{{ $photo }}" alt="Photo of {{ $name }}" loading="lazy" class="h-9 w-9 shrink-0 rounded-full" style="object-fit: cover">
    @else
        <x-recruitment.avatar-initials :name="$name" />
    @endif
    <div class="min-w-0">
        <p class="truncate font-medium text-gray-950 dark:text-white">{{ $name }}</p>
        @if ($subtitle)
            <p class="truncate text-xs text-gray-500 dark:text-gray-400">{{ $subtitle }}</p>
        @endif
    </div>
</div>
