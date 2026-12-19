<x-filament-panels::page>
    <x-filament::section heading="What your people see" description="Your logo and name sit over the sign-in form; your banner fills the left side.">
        @include('filament.components.sign-in-preview')
    </x-filament::section>

    <x-filament::section heading="Your sign-in address" description="Share this address: it always opens with your name and logo, on any device.">
        <div class="flex flex-wrap items-center gap-3" x-data="{ copied: false }">
            <code class="rounded-lg bg-gray-100 px-3 py-2 text-sm break-all text-gray-950 dark:bg-white/5 dark:text-white">{{ $address }}</code>
            <x-filament::button color="gray" size="sm" icon="heroicon-m-clipboard-document" x-on:click="navigator.clipboard.writeText({{ \Illuminate\Support\Js::from($address) }}).then(() => { copied = true; setTimeout(() => copied = false, 2000) })">
                <span x-text="copied ? 'Copied' : 'Copy address'">Copy address</span>
            </x-filament::button>
        </div>
        <p class="mt-3 text-sm text-gray-500 dark:text-gray-400">A browser someone has already signed in on remembers your organisation, so the usual address shows it there too.</p>
    </x-filament::section>
</x-filament-panels::page>
