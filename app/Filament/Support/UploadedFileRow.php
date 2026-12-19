<?php

namespace App\Filament\Support;

use Filament\Forms\Components\FileUpload;

/**
 * How every upload field shows a file: one compact row saying it is uploaded, never the picture itself, which pushed
 * the rest of the form off the screen (owner, 2026-12-18). A click on the row opens the file in a new window. Only the
 * round profile photo keeps its picture, since there the picture is the value.
 */
class UploadedFileRow
{
    /**
     * Runs inside the upload field's own Alpine scope. A file just chosen is opened from the browser. A saved one is
     * opened with a link asked for at that moment: the link a page was rendered with lasts five minutes
     * (PrivateFileController). What a browser cannot show, such as a Word file, is downloaded under its own name.
     */
    private const string OPEN_ON_CLICK = <<<'JS'
        (async () => {
            const row = $event.target.closest('.filepond--item')
            if (! row || $event.target.closest('button')) return

            const file = pond?.getFiles().find((file) => row.id === `filepond--item-${file.id}`)
            if (! file) return

            $event.preventDefault()

            const isShownByBrowser = /^(application\/pdf|image\/(jpeg|png|webp|gif))$/.test(file.fileType ?? '')
            const isNew = file.source instanceof File
            const tab = isShownByBrowser ? window.open('', '_blank') : null

            let url = null
            if (isNew) {
                url = URL.createObjectURL(file.file)
                setTimeout(() => URL.revokeObjectURL(url), 60000)
            } else {
                const key = uploadedFileIndex[file.source]
                const saved = (await $callSchemaComponentMethod('getUploadedFiles', {}, { async: true }))?.[key]
                url = saved?.openableUrl ?? saved?.url
            }

            if (! url) return tab?.close()

            if (tab) {
                tab.opener = null
                tab.location.href = url
                return
            }

            const link = document.createElement('a')
            link.href = url
            link.download = file.filename
            link.click()
        })()
        JS;

    public static function configure(FileUpload $upload): FileUpload
    {
        return $upload
            ->previewable(fn (FileUpload $component): bool => $component->isAvatar())
            ->openable(fn (FileUpload $component): bool => ! $component->isAvatar())
            ->extraAlpineAttributes(fn (FileUpload $component): array => $component->isAvatar() ? [] : ['x-on:click' => self::OPEN_ON_CLICK], merge: true);
    }
}
