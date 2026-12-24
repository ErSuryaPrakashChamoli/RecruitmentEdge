<?php

namespace App\Services;

/**
 * The watermark of an offer letter: the company's name and "CONFIDENTIAL", light grey, slanting up across every page
 * again and again. It is a picture behind the words, not part of them, the same in the PDF and in the Word letter.
 */
final class LetterWatermark
{
    /** A4, in points. */
    public const array A4 = [595.28, 841.89];

    private const int DOTS = 100;

    private const int ANGLE = 35;

    private const float FONT_SIZE = 16;

    /** How much of the page around it a picture for a PDF also covers, whatever the page's margins are. */
    private const int BEYOND_MARGIN = 110;

    /** @var array<string, string> pictures already drawn by this process, by their words and size */
    private static array $drawn = [];

    /**
     * The words of the watermark, for the company of the letter.
     */
    public static function text(string $company): string
    {
        $company = trim($company);

        return $company !== '' ? mb_strtoupper($company).'  ·  CONFIDENTIAL' : 'CONFIDENTIAL';
    }

    /**
     * @param  string  $text  the words of the watermark (text())
     * @return string the bytes of a PNG as large as the page
     */
    public static function picture(string $text, float $widthPoints = self::A4[0], float $heightPoints = self::A4[1]): string
    {
        $key = "{$text}|{$widthPoints}|{$heightPoints}";

        // Drawing one takes a quarter of a second; a worker making many letters of one company draws it once.
        if (! isset(self::$drawn[$key])) {
            self::$drawn = [...array_slice(self::$drawn, -3, null, true), $key => self::draw($text, $widthPoints, $heightPoints)];
        }

        return self::$drawn[$key];
    }

    private static function draw(string $text, float $widthPoints, float $heightPoints): string
    {
        $width = max(1, (int) round($widthPoints / 72 * self::DOTS));
        $height = max(1, (int) round($heightPoints / 72 * self::DOTS));
        $font = base_path('vendor/dompdf/dompdf/lib/fonts/DejaVuSans-Bold.ttf');

        // White, not see-through: a see-through picture takes the PDF a second longer to make, and behind the words the
        // two look the same.
        $page = imagecreatetruecolor($width, $height);
        imagefill($page, 0, 0, (int) imagecolorallocate($page, 255, 255, 255));
        $ink = (int) imagecolorallocate($page, 214, 219, 226);

        $box = (array) imagettfbbox(self::FONT_SIZE, 0, $font, $text);
        $textWidth = abs($box[2] - $box[0]);
        $textHeight = abs($box[1] - $box[7]);
        $along = $textWidth + 8 * $textHeight;
        $across = 9 * $textHeight;
        [$cos, $sin] = [cos(deg2rad(self::ANGLE)), sin(deg2rad(self::ANGLE))];
        [$middleX, $middleY, $reach] = [$width / 2, $height / 2, hypot($width, $height) / 2 + $along];

        // Rows slant up to the right; every other row starts half a step on, so the words do not stand in columns.
        for ($row = 0, $v = -$reach; $v <= $reach; $row++, $v += $across) {
            for ($u = -$reach - ($row % 2) * $along / 2; $u <= $reach; $u += $along) {
                $x = $middleX + $u * $cos + $v * $sin;
                $y = $middleY - $u * $sin + $v * $cos;

                if ($x > -$textWidth && $x < $width && $y > 0 && $y < $height + $textWidth) {
                    imagettftext($page, self::FONT_SIZE, self::ANGLE, (int) round($x), (int) round($y), $ink, $font, $text);
                }
            }
        }

        // A few shades of grey are all it has, which keeps the file small.
        imagetruecolortopalette($page, false, 16);
        imageresolution($page, self::DOTS, self::DOTS);
        ob_start();
        imagepng($page, null, 9);

        return (string) ob_get_clean();
    }

    /**
     * The watermark for a PDF made from HTML: on every page, behind everything else on it. It reaches past the page's
     * margins on each side, so it covers the page whatever they are.
     *
     * @param  string  $text  the words of the watermark (text())
     */
    public static function html(string $text): string
    {
        [$width, $height] = [self::A4[0] + 2 * self::BEYOND_MARGIN, self::A4[1] + 2 * self::BEYOND_MARGIN];
        $picture = base64_encode(self::picture($text, $width, $height));

        // A picture and not a box: a converted Word letter puts each section in a box of its own, and a page break before
        // every box that follows another.
        return '<img src="data:image/png;base64,'.$picture.'" alt="" style="position: fixed; top: -'.self::BEYOND_MARGIN.'pt; left: -'.self::BEYOND_MARGIN.'pt; width: '.$width.'pt; height: '.$height.'pt; z-index: -1;">';
    }
}
