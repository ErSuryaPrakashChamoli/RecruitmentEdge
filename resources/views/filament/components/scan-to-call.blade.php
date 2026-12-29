{{-- The candidate's number as a code: the camera of any mobile reads it and offers to dial. --}}
<div class="flex flex-wrap items-center gap-4">
    <img src="{{ $code }}" alt="Code to scan with your mobile to call {{ $number }}" class="size-40 shrink-0 rounded-lg bg-white p-2">
    <div class="min-w-0 flex-1 space-y-2 text-sm">
        <p class="text-lg font-semibold">{{ $number }}</p>
        <p>Point your mobile's camera at the code, then tap the number to call.</p>
        <p><a href="{{ $url }}" class="text-primary-600 underline dark:text-primary-400">Call from this computer instead</a></p>
    </div>
</div>
