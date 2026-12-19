<?php

use App\Service\WebAppIcon;
use App\Service\WebAppManifest;
use PHPUnit\Framework\TestCase;

final class WebAppIconTest extends TestCase
{
    protected function setUp(): void
    {
        if (!extension_loaded('gd')) self::markTestSkipped('GD is required.');
    }

    private function logo(int $width, int $height, array $rgb): string
    {
        $image = imagecreatetruecolor($width, $height);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
        imagefilledrectangle($image, intdiv($width, 4), intdiv($height, 4), intdiv($width * 3, 4), intdiv($height * 3, 4), imagecolorallocate($image, ...$rgb));
        ob_start();
        imagepng($image);
        return (string) ob_get_clean();
    }

    private function pixel(string $png, int $x, int $y): int
    {
        return imagecolorat(imagecreatefromstring($png), $x, $y) & 0xFFFFFF;
    }

    public function testWideLogoBecomesAnInstallableSquareIcon(): void
    {
        $png = WebAppIcon::render($this->logo(600, 200, [0, 100, 90]), 'Example', '#00BAB1');
        self::assertSame('512x512', WebAppManifest::iconSizes(getimagesizefromstring($png)));
        self::assertSame(0xFFFFFF, $this->pixel($png, 2, 2));
        self::assertSame(0x00645A, $this->pixel($png, 256, 256));
    }

    public function testWhiteLogoIsDrawnOnTheThemeColor(): void
    {
        $png = WebAppIcon::render($this->logo(600, 200, [255, 255, 255]), 'Example', '#00BAB1');
        self::assertSame(0x00BAB1, $this->pixel($png, 2, 2));
        self::assertSame(0xFFFFFF, $this->pixel($png, 256, 256));
    }

    public function testMissingOrInvalidLogoStillGivesAnIcon(): void
    {
        foreach ([null, '', '<svg/>'] as $content) {
            $png = WebAppIcon::render($content, 'Example', '#00BAB1');
            self::assertSame('512x512', WebAppManifest::iconSizes(getimagesizefromstring($png)));
            self::assertSame(0x00BAB1, $this->pixel($png, 2, 2));
        }
    }

    public function testLightThemeColorIsReplacedBehindTheInitial(): void
    {
        self::assertSame(0x1F2937, $this->pixel(WebAppIcon::render(null, 'Example', '#FFFFFF'), 2, 2));
    }

    public function testRendersTheRequestedManifestSizes(): void
    {
        foreach ([192, 512] as $size) {
            $image = imagecreatefromstring(WebAppIcon::render($this->logo(600, 200, [0, 100, 90]), 'Example', '#00BAB1', null, $size));
            self::assertSame([$size, $size], [imagesx($image), imagesy($image)]);
        }
        self::assertSame(512, WebAppIcon::normalizeSize('999'));
        self::assertSame(192, WebAppIcon::normalizeSize('192'));
    }

    public function testMaskableIconKeepsTheArtworkInsideTheSafeZone(): void
    {
        $image = imagecreatetruecolor(400, 400);
        imagefill($image, 0, 0, imagecolorallocate($image, 0, 0, 0));
        ob_start();
        imagepng($image);
        $logo = (string) ob_get_clean();
        $any = WebAppIcon::render($logo, 'Example', '#00BAB1', null, 512, false);
        $maskable = WebAppIcon::render($logo, 'Example', '#00BAB1', null, 512, true);
        // Opaque black artwork: "any" fills 78% of the canvas, the maskable one only 56% (x=100 is outside it).
        self::assertSame(0x000000, $this->pixel($any, 100, 256));
        self::assertNotSame(0x000000, $this->pixel($maskable, 100, 256));
        self::assertSame(0x000000, $this->pixel($maskable, 256, 256));
    }
}
