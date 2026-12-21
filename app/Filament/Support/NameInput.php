<?php

namespace App\Filament\Support;

use App\Services\NameCase;
use Filament\Forms\Components\TextInput;

/**
 * A name that puts itself right (NameCase): the field shows it as soon as it is left, and it is saved that way. For a
 * person by default; words() for a company, a job title or a school. Every field for such a name is one of these.
 */
class NameInput extends TextInput
{
    protected bool $isPerson = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->maxLength(255)
            ->autocapitalize('words')
            ->extraAlpineAttributes(fn (): array => ['x-on:blur' => self::correction($this->isPerson)])
            ->dehydrateStateUsing(self::kept(...));
    }

    public function words(): static
    {
        $this->isPerson = false;

        return $this;
    }

    private function kept(?string $state): ?string
    {
        return $this->isPerson ? NameCase::person($state) : NameCase::words($state);
    }

    /**
     * resources/js/name-case.js, for a page without a script of its own.
     */
    private static function correction(bool $isPerson): string
    {
        $written = $isPerson
            ? 'text.toLowerCase().replace(/(^|[^\\p{L}\\p{M}\\p{N}])(\\p{L})/gu, capital)'
            : "text.split(' ').map((word, place) => /\\p{Lu}|\\p{L}[.@]\\p{L}{2}/u.test(word) || (place > 0 && ['a','an','and','at','by','for','in','of','on','or','the','to'].includes(word)) ? word : word.replace(/(^[^\\p{L}\\p{N}]*|\\/)(\\p{L})/gu, capital)).join(' ')";

        return <<<JS
            (() => {
                const capital = (_, before, letter) => before + letter.toUpperCase();
                const text = \$el.value.trim().replace(/\\s+/gu, ' ');
                const written = {$written};
                if (written === \$el.value) return;
                \$el.value = written;
                \$el.dispatchEvent(new Event('input', { bubbles: true }));
            })()
            JS;
    }
}
