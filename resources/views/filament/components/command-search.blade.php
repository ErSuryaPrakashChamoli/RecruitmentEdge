{{-- The search box in the top bar, and the browser side of the command search it opens (App\Livewire\CommandPalette). --}}
<button type="button" class="re-command-trigger" x-data x-on:click="$dispatch('command-search-open')" aria-haspopup="dialog" aria-keyshortcuts="Control+K Meta+K /">
    <x-filament::icon icon="heroicon-m-magnifying-glass" class="size-4 shrink-0" />
    <span class="re-command-trigger-text">Search candidate or action</span>
    <kbd x-text="/Mac|iPhone|iPad/.test(navigator.userAgent) ? '⌘K' : 'Ctrl K'">Ctrl K</kbd>
</button>

<script>
    window.reCommandSearch ??= () => ({
        isOpen: false,
        activeId: null,

        init() {
            // Results are drawn by the server: after each change, keep a valid row highlighted.
            new MutationObserver(() => this.highlight()).observe(this.$refs.list, { childList: true, subtree: true });
        },
        options() {
            return [...this.$refs.list.querySelectorAll('[role="option"]')];
        },
        highlight() {
            const options = this.options();

            if (! options.some((option) => option.id === this.activeId)) {
                this.activeId = options[0]?.id ?? null;
            }
        },
        open() {
            if (this.isOpen) return;

            this.isOpen = true;
            this.$wire.opened();
            this.$nextTick(() => this.$refs.input.focus());
        },
        close() {
            this.isOpen = false;
        },
        move(step) {
            const options = this.options();
            const index = options.findIndex((option) => option.id === this.activeId);

            if (! options.length) return;

            const next = options[(index + step + options.length) % options.length];
            this.activeId = next.id;
            next.scrollIntoView({ block: 'nearest' });
        },
        choose(option = null, event = null) {
            option ??= document.getElementById(this.activeId);

            if (! option) return;
            if (option.dataset.pick) return this.pick(option.dataset.pick);
            if (! option.dataset.url) return;
            if (event && (event.ctrlKey || event.metaKey)) return window.open(option.dataset.url, '_blank', 'noopener');

            this.close();
            window.location.assign(option.dataset.url);
        },
        pick(id) {
            this.$refs.input.value = '';
            this.$wire.pick(id).then(() => this.$refs.input.focus());
        },
        setMode(mode) {
            this.$wire.setMode(mode).then(() => this.$refs.input.focus());
        },
        nextMode(event) {
            if (this.$wire.picking) return;

            event.preventDefault();
            const modes = ['all', 'candidates', 'actions'];
            this.setMode(modes[(modes.indexOf(this.$wire.mode) + (event.shiftKey ? 2 : 1)) % modes.length]);
        },
        shortcut(event) {
            if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 'k') {
                event.preventDefault();
                this.isOpen ? this.close() : this.open();

                return;
            }

            const typing = event.target.closest?.('input, textarea, select, [contenteditable="true"]');

            if (event.key === '/' && ! this.isOpen && ! typing && ! event.ctrlKey && ! event.metaKey && ! event.altKey) {
                event.preventDefault();
                this.open();
            }
        },
    });
</script>
