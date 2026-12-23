<?php

namespace App\Services;

use App\Models\OfferLetterTemplate;
use App\Services\Tenancy\TenantStorage;
use App\Services\Website\PictureFile;
use DomainException;
use GdImage;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The company's logo as offer letters need it: read from a PNG, JPEG or WebP, made small, kept see-through where it is,
 * and without what a camera adds to a file. It is stored as a PNG that says how large it stands in a letter (its dots per
 * inch), so the PDF and the Word letter show it in the same size.
 */
final class LetterLogo
{
    /** @var array<int, string> */
    public const array MIMES = ['image/png', 'image/jpeg', 'image/webp'];

    public const int MAX_KB = 3072;

    /** Reading a larger one takes more memory than a request has. */
    private const int MAX_SIDE = 4000;

    private const int WIDTH = 800;

    private const int HEIGHT = 300;

    private const int LETTER_WIDTH = 190;

    private const int LETTER_HEIGHT = 56;

    /**
     * Stores the logo on the private disk.
     *
     * @return string its path
     *
     * @throws DomainException with a message for the person uploading
     */
    public static function store(string $realPath): string
    {
        $path = TenantStorage::path(OfferLetterTemplate::LOGO_AREA).'/'.Str::uuid().'.png';
        Storage::disk('local')->put($path, self::prepare($realPath));

        return $path;
    }

    /**
     * @return string the bytes of the PNG
     *
     * @throws DomainException with a message for the person uploading
     */
    public static function prepare(string $realPath): string
    {
        $file = PictureFile::check($realPath);

        if (! in_array($file->mime, self::MIMES, true)) {
            throw new DomainException('Upload the logo as a PNG, JPEG or WebP picture.');
        }

        if (max($file->width, $file->height) > self::MAX_SIDE) {
            throw new DomainException("That picture is too large ({$file->width} × {$file->height} pixels). Keep each side under ".self::MAX_SIDE.' pixels.');
        }

        $picture = @imagecreatefromstring((string) file_get_contents($realPath));

        if ($picture === false) {
            throw new DomainException('That file is not a picture the server can read.');
        }

        $logo = self::fit($picture);

        // How many dots make an inch, so that whoever shows it without being told a size shows it as large as a logo.
        $dots = (int) max(96, round(96 * max(imagesx($logo) / self::LETTER_WIDTH, imagesy($logo) / self::LETTER_HEIGHT)));
        imageresolution($logo, $dots, $dots);

        ob_start();
        imagepng($logo, null, 9);

        return (string) ob_get_clean();
    }

    /**
     * How large the logo stands in a letter, whatever the size of its picture.
     *
     * @param  int  $highest  how high it may be, in pixels: less in the header of a letterhead
     * @return array{int, int} width and height in pixels
     */
    public static function sizeInLetter(string $path, int $highest = self::LETTER_HEIGHT): array
    {
        [$width, $height] = getimagesize($path) ?: [self::LETTER_WIDTH, self::LETTER_HEIGHT];
        $scale = min(1, self::LETTER_WIDTH / $width, min($highest, self::LETTER_HEIGHT) / $height);

        return [max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale))];
    }

    /**
     * The logo as a picture in a PDF letter.
     *
     * @param  int  $highest  how high it may be, in pixels
     */
    public static function html(string $path, int $highest = self::LETTER_HEIGHT): string
    {
        [$width, $height] = self::sizeInLetter($path, $highest);

        return '<img src="data:image/png;base64,'.base64_encode((string) file_get_contents($path)).'" alt="" style="width: '.$width.'px; height: '.$height.'px;">';
    }

    /**
     * Made smaller where it is too large, with what is see-through kept so.
     */
    private static function fit(GdImage $picture): GdImage
    {
        [$width, $height] = [imagesx($picture), imagesy($picture)];
        $scale = min(1, self::WIDTH / $width, self::HEIGHT / $height);
        $logo = imagecreatetruecolor(max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale)));
        imagealphablending($logo, false);
        imagesavealpha($logo, true);
        imagefill($logo, 0, 0, (int) imagecolorallocatealpha($logo, 255, 255, 255, 127));
        imagecopyresampled($logo, $picture, 0, 0, 0, 0, imagesx($logo), imagesy($logo), $width, $height);

        return $logo;
    }
}
