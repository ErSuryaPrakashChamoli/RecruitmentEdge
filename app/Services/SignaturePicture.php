<?php

namespace App\Services;

use App\Models\SigningAuthority;
use App\Services\Tenancy\TenantStorage;
use App\Services\Website\PictureFile;
use DomainException;
use GdImage;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * The picture of a signature as letters need it: read from a photo, a scan or a PNG, with the paper made white and the
 * empty part of it cut away, small, and without what a camera adds to a file. The PDF and the Word letter both use it as
 * it is.
 */
final class SignaturePicture
{
    /** @var array<int, string> */
    public const array MIMES = ['image/png', 'image/jpeg'];

    public const int MAX_KB = 3072;

    /** Reading a larger one takes more memory than a request has. */
    private const int MAX_SIDE = 4000;

    private const int WIDTH = 900;

    private const int HEIGHT = 320;

    private const int LETTER_WIDTH = 165;

    private const int LETTER_HEIGHT = 48;

    /** Large enough to work on; every pixel of it is looked at. */
    private const int WORKING_SIDE = 1100;

    /** The light falls unevenly on a photographed sheet, so the paper is judged in squares of this size. */
    private const int SQUARE = 40;

    /** As bright as this share of the paper around it, a pixel is paper too. */
    private const float PAPER = 0.8;

    /**
     * Stores the signature on the private disk.
     *
     * @return string its path
     *
     * @throws DomainException with a message for the person uploading
     */
    public static function store(string $realPath): string
    {
        $path = TenantStorage::path(SigningAuthority::FILE_DIRECTORY).'/'.Str::uuid().'.png';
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
            throw new DomainException('Upload the signature as a PNG or JPEG picture.');
        }

        if (max($file->width, $file->height) > self::MAX_SIDE) {
            throw new DomainException("That picture is too large ({$file->width} × {$file->height} pixels). Keep each side under ".self::MAX_SIDE.' pixels.');
        }

        $picture = @imagecreatefromstring((string) file_get_contents($realPath));

        if ($picture === false) {
            throw new DomainException('That file is not a picture the server can read.');
        }

        $signature = self::withoutPaper(self::fit(self::onWhite(self::upright($picture, $file->mime, $realPath)), self::WORKING_SIDE, self::WORKING_SIDE));
        $signature = self::fit($signature, self::WIDTH, self::HEIGHT);

        // How many dots make an inch, so that whoever shows it without being told a size shows it as large as a signature.
        $dots = (int) round(96 * max(imagesx($signature) / self::LETTER_WIDTH, imagesy($signature) / self::LETTER_HEIGHT));
        imageresolution($signature, $dots, $dots);

        ob_start();
        imagepng($signature, null, 9);

        return (string) ob_get_clean();
    }

    /**
     * How large a signature stands in a letter, whatever the size of its picture.
     *
     * @return array{int, int} width and height in pixels
     */
    public static function sizeInLetter(string $path): array
    {
        [$width, $height] = getimagesize($path) ?: [self::LETTER_WIDTH, self::LETTER_HEIGHT];
        $scale = min(self::LETTER_WIDTH / $width, self::LETTER_HEIGHT / $height);

        return [max(1, (int) round($width * $scale)), max(1, (int) round($height * $scale))];
    }

    /**
     * A phone keeps a photo as the camera saw it and only notes how it was held.
     */
    private static function upright(GdImage $picture, string $mime, string $realPath): GdImage
    {
        $held = $mime === 'image/jpeg' && function_exists('exif_read_data') ? (@exif_read_data($realPath)['Orientation'] ?? 1) : 1;
        $turn = match ((int) $held) {
            3 => 180,
            6 => 270,
            8 => 90,
            default => 0,
        };

        return $turn !== 0 ? (imagerotate($picture, $turn, 0) ?: $picture) : $picture;
    }

    private static function onWhite(GdImage $picture): GdImage
    {
        $paper = imagecreatetruecolor(imagesx($picture), imagesy($picture));
        imagefill($paper, 0, 0, (int) imagecolorallocate($paper, 255, 255, 255));
        imagecopy($paper, $picture, 0, 0, 0, 0, imagesx($picture), imagesy($picture));

        return $paper;
    }

    /**
     * Made smaller where it is too large.
     */
    private static function fit(GdImage $picture, int $width, int $height): GdImage
    {
        $scale = min(1, $width / imagesx($picture), $height / imagesy($picture));

        return $scale < 1
            ? (imagescale($picture, max(1, (int) round(imagesx($picture) * $scale)), max(1, (int) round(imagesy($picture) * $scale)), IMG_BICUBIC) ?: $picture)
            : $picture;
    }

    /**
     * The ink alone on white, cut to its size.
     *
     * @throws DomainException when there is nothing on the paper
     */
    private static function withoutPaper(GdImage $picture): GdImage
    {
        [$width, $height] = [imagesx($picture), imagesy($picture)];
        [$paper, $squares] = self::paperOf($picture);
        $white = (int) imagecolorallocate($picture, 255, 255, 255);
        $rows = $columns = [];

        for ($y = 0; $y < $height; $y++) {
            for ($x = 0; $x < $width; $x++) {
                $color = imagecolorat($picture, $x, $y);
                $brightness = self::brightness($color) / max($squares[intdiv($y, self::SQUARE)][intdiv($x, self::SQUARE)], $paper * 0.6);

                if ($brightness >= self::PAPER) {
                    imagesetpixel($picture, $x, $y, $white);

                    continue;
                }

                // Where the pen thins out the ink fades into the white, which keeps the line smooth.
                $ink = min(1, (self::PAPER - $brightness) / 0.3);
                $faded = fn (int $shade): int => (int) round(255 - (255 - $shade) * $ink);
                imagesetpixel($picture, $x, $y, ($faded(($color >> 16) & 0xFF) << 16) | ($faded(($color >> 8) & 0xFF) << 8) | $faded($color & 0xFF));

                if ($ink > 0.5) {
                    $rows[$y] = ($rows[$y] ?? 0) + 1;
                    $columns[$x] = ($columns[$x] ?? 0) + 1;
                }
            }
        }

        // A single dark dot in a row is dust.
        $rows = array_keys(array_filter($rows, fn (int $dots): bool => $dots > 1));
        $columns = array_keys(array_filter($columns, fn (int $dots): bool => $dots > 1));

        if (count($rows) < 5 || count($columns) < 5) {
            throw new DomainException('No signature can be seen in that picture. Sign in dark ink on white paper and upload a clear photo or scan.');
        }

        [$top, $left, $margin] = [min($rows), min($columns), 4];
        $x = max(0, $left - $margin);
        $y = max(0, $top - $margin);

        return imagecrop($picture, [
            'x' => $x,
            'y' => $y,
            'width' => min($width, max($columns) + 1 + $margin) - $x,
            'height' => min($height, max($rows) + 1 + $margin) - $y,
        ]) ?: $picture;
    }

    /**
     * How bright the paper is: of the whole sheet, and in each square of it.
     *
     * @return array{float, array<int, array<int, float>>}
     */
    private static function paperOf(GdImage $picture): array
    {
        $squares = [];

        for ($y = 0; $y < imagesy($picture); $y += 2) {
            for ($x = 0; $x < imagesx($picture); $x += 2) {
                $square = &$squares[intdiv($y, self::SQUARE)][intdiv($x, self::SQUARE)];
                $square = max($square ?? 1.0, self::brightness((int) imagecolorat($picture, $x, $y)));
                unset($square);
            }
        }

        $all = array_merge(...$squares);
        sort($all);

        return [$all[intdiv(count($all) * 9, 10)], $squares];
    }

    private static function brightness(int $color): float
    {
        return 0.299 * (($color >> 16) & 0xFF) + 0.587 * (($color >> 8) & 0xFF) + 0.114 * ($color & 0xFF);
    }
}
