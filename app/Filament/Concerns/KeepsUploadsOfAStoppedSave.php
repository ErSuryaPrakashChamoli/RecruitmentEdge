<?php

namespace App\Filament\Concerns;

use Livewire\Attributes\Locked;

/**
 * For Create/Edit record pages whose upload fields refuse a path they did not upload (preventFilePathTampering). A save
 * stores the chosen files before the page's own checks run; when one of them stops the save, the form holds the stored
 * paths instead of the uploads, and pressing Save again sent them back as paths the field had never seen: "contains a
 * file path that is not permitted" (live, 2026-12-24). The page remembers what it stored, so the second press saves them.
 */
trait KeepsUploadsOfAStoppedSave
{
    /**
     * Locked: the browser cannot add a path of its own.
     *
     * @var list<string>
     */
    #[Locked]
    public array $storedUploadPaths = [];

    public function storedThisUpload(string $path): bool
    {
        return in_array($path, $this->storedUploadPaths, true);
    }

    /**
     * Call first in mutateFormDataBeforeCreate()/mutateFormDataBeforeSave(), where the uploads are already stored.
     *
     * @param  array<string, mixed>  $data
     */
    protected function rememberStoredUploads(array $data, string ...$fields): void
    {
        foreach ($fields as $field) {
            if (is_string($path = $data[$field] ?? null) && filled($path) && ! $this->storedThisUpload($path)) {
                $this->storedUploadPaths[] = $path;
            }
        }
    }
}
