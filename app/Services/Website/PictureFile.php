<?php

namespace App\Services\Website;

use DomainException;
use Throwable;

/**
 * An uploaded picture that will be shown to people who are not signed in (the website's media library, an
 * organisation's sign-in logo and banner). The server decides from the bytes — never the file name or the browser's
 * claim — that it is a JPEG, PNG, WebP or GIF of a sensible size; SVG and anything active is refused. Photos lose their
 * camera metadata (location, device) when Imagick is available to rewrite them.
 */
final class PictureFile
{
    /**
     * @var array<string, string> mime => extension
     */
    public const array MIMES = ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp', 'image/gif' => 'gif'];

    public const int MAX_KB = 5120;

    public const int MAX_SIDE = 8000;

    private function __construct(
        private readonly string $path,
        public readonly string $mime,
        public readonly int $width,
        public readonly int $height,
    ) {}

    /**
     * @throws DomainException with a message for the person uploading
     */
    public static function check(string $realPath): self
    {
        $bytes = is_file($realPath) ? (int) filesize($realPath) : 0;

        if ($bytes <= 0) {
            throw new DomainException('The file is empty.');
        }

        if ($bytes > self::MAX_KB * 1024) {
            throw new DomainException('Pictures can be up to '.(self::MAX_KB / 1024).' MB. Make it smaller (about 2000 pixels wide is plenty) and upload it again.');
        }

        $mime = (string) (new \finfo(FILEINFO_MIME_TYPE))->file($realPath);

        if (! array_key_exists($mime, self::MIMES)) {
            throw new DomainException('Upload a JPEG, PNG, WebP or GIF picture. SVG and other files are not accepted.');
        }

        $size = @getimagesize($realPath);

        if ($size === false || $size[0] < 1 || $size[1] < 1) {
            throw new DomainException('That file is not a picture the server can read.');
        }

        if ($size[0] > self::MAX_SIDE || $size[1] > self::MAX_SIDE) {
            throw new DomainException('That picture is too large ('.$size[0].' × '.$size[1].' pixels). Keep each side under '.self::MAX_SIDE.' pixels.');
        }

        return new self($realPath, $mime, (int) $size[0], (int) $size[1]);
    }

    public function extension(): string
    {
        return self::MIMES[$this->mime];
    }

    /**
     * The bytes to store: without camera metadata (EXIF, GPS) when Imagick is available; GIFs are kept as they are.
     */
    public function contents(): string
    {
        return $this->withoutMetadata() ?? (string) file_get_contents($this->path);
    }

    private function withoutMetadata(): ?string
    {
        if ($this->mime === 'image/gif' || ! class_exists(\Imagick::class)) {
            return null;
        }

        try {
            $image = new \Imagick($this->path);
            $image->stripImage();
            $blob = $image->getImagesBlob();
            $image->clear();

            return $blob !== '' ? $blob : null;
        } catch (Throwable $e) {
            report($e);

            return null;
        }
    }
}
