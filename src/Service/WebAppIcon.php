<?php

namespace App\Service;

/**
 * Square install icon (PNG) for domains whose company has no square image: browsers only offer the
 * installation when the manifest has a square icon. Wide logos are centered on a square canvas; without
 * a usable logo the icon is the initial of the company on the theme color.
 */
final class WebAppIcon
{
    public const SIZE = 512;
    /** Kept inside the safe zone of the round/squircle masks applied by the launchers. */
    private const LOGO_RATIO = 0.78;
    private const MAX_SOURCE_PIXELS = 40_000_000;

    /** Sizes the manifest advertises (Chrome requires 192 and 512). */
    public const SIZES = [192, 512];
    /** Maskable icons keep the artwork inside the 80% safe circle of the adaptive-icon masks. */
    private const MASKABLE_RATIO = 0.56;

    public static function normalizeSize(mixed $value): int
    {
        return in_array((int) $value, self::SIZES, true) ? (int) $value : self::SIZE;
    }

    public static function render(?string $logo, string $name, string $themeColor, ?string $font = null, int $size = self::SIZE, bool $maskable = false): string
    {
        $canvas = imagecreatetruecolor($size, $size);
        $ratio = $maskable ? self::MASKABLE_RATIO : self::LOGO_RATIO;
        $source = self::decode($logo);
        if ($source) {
            // A white logo would vanish on white: it goes on the theme color.
            $background = self::isLight($source) ? self::darkEnough($themeColor) : '#FFFFFF';
            self::fill($canvas, $background);
            $width = imagesx($source);
            $height = imagesy($source);
            $scale = $size * $ratio / max($width, $height);
            $targetWidth = max(1, (int) round($width * $scale));
            $targetHeight = max(1, (int) round($height * $scale));
            imagealphablending($canvas, true);
            imagecopyresampled(
                $canvas,
                $source,
                intdiv($size - $targetWidth, 2),
                intdiv($size - $targetHeight, 2),
                0,
                0,
                $targetWidth,
                $targetHeight,
                $width,
                $height,
            );
        } else {
            self::fill($canvas, self::darkEnough($themeColor));
            self::initial($canvas, $name, $font, $size, $maskable);
        }

        ob_start();
        imagepng($canvas, null, 9);
        return (string) ob_get_clean();
    }

    private static function decode(?string $content): ?\GdImage
    {
        if ($content === null || $content === '') return null;
        $size = @getimagesizefromstring($content);
        if (!$size || $size[0] < 1 || $size[1] < 1 || $size[0] * $size[1] > self::MAX_SOURCE_PIXELS) return null;
        $image = @imagecreatefromstring($content);
        if (!$image) return null;
        if (!imageistruecolor($image)) imagepalettetotruecolor($image);
        return $image;
    }

    /** Average luminance of the visible pixels, sampled on a grid. */
    private static function isLight(\GdImage $image): bool
    {
        $sum = 0.0;
        $count = 0;
        $stepX = max(1, intdiv(imagesx($image), 64));
        $stepY = max(1, intdiv(imagesy($image), 64));
        $transparent = false;
        for ($y = 0; $y < imagesy($image); $y += $stepY) {
            for ($x = 0; $x < imagesx($image); $x += $stepX) {
                $color = imagecolorat($image, $x, $y);
                if ((($color >> 24) & 0x7F) > 100) {
                    $transparent = true;
                    continue;
                }
                $sum += self::luminance(($color >> 16) & 0xFF, ($color >> 8) & 0xFF, $color & 0xFF);
                $count++;
            }
        }
        // An opaque image already carries its own background.
        return $transparent && $count > 0 && $sum / $count > 0.85;
    }

    private static function darkEnough(string $color): string
    {
        $color = WebAppManifest::normalizeColor($color) ?? '#FFFFFF';
        return self::luminance(...self::rgb($color)) > 0.85 ? '#1F2937' : $color;
    }

    private static function initial(\GdImage $canvas, string $name, ?string $font, int $size, bool $maskable): void
    {
        $letter = preg_match('/[\p{L}\p{N}]/u', $name, $match) ? mb_strtoupper($match[0]) : '';
        if ($letter === '' || $font === null || !is_file($font)) return;
        $white = imagecolorallocate($canvas, 255, 255, 255);
        $fontSize = $size * ($maskable ? 0.3 : 0.42);
        $box = imagettfbbox($fontSize, 0, $font, $letter);
        if (!$box) return;
        $x = (int) round(($size - ($box[2] - $box[0])) / 2 - $box[0]);
        $y = (int) round(($size - ($box[1] - $box[7])) / 2 - $box[7]);
        imagettftext($canvas, $fontSize, 0, $x, $y, $white, $font, $letter);
    }

    private static function fill(\GdImage $canvas, string $color): void
    {
        imagefill($canvas, 0, 0, imagecolorallocate($canvas, ...self::rgb($color)));
    }

    /** @return array{0: int, 1: int, 2: int} */
    private static function rgb(string $color): array
    {
        return array_map('hexdec', str_split(ltrim($color, '#'), 2));
    }

    private static function luminance(int $red, int $green, int $blue): float
    {
        return (0.299 * $red + 0.587 * $green + 0.114 * $blue) / 255;
    }
}
