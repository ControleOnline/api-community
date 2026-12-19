<?php

use App\Service\WebAppManifest;
use PHPUnit\Framework\TestCase;

final class WebAppManifestTest extends TestCase
{
    public function testHostIsNormalizedAndRejectsAnythingElse(): void
    {
        self::assertSame('app.example.com', WebAppManifest::normalizeHost(' App.Example.com '));
        self::assertSame('app.example.com', WebAppManifest::normalizeHost('https://app.example.com/path'));
        self::assertSame('localhost:8081', WebAppManifest::normalizeHost('localhost:8081'));
        self::assertNull(WebAppManifest::normalizeHost('app.example.com/../x'));
        self::assertNull(WebAppManifest::normalizeHost('<script>'));
        self::assertNull(WebAppManifest::normalizeHost(['a']));
        self::assertNull(WebAppManifest::normalizeHost(''));
    }

    public function testColorsAreOpaqueHex(): void
    {
        self::assertSame('#6B3924', WebAppManifest::normalizeColor('#6b3924'));
        self::assertSame('#D6A63D', WebAppManifest::normalizeColor('#D6A63D1F'));
        self::assertSame('#FFFFFF', WebAppManifest::normalizeColor('#fff'));
        self::assertNull(WebAppManifest::normalizeColor('var(--primary)'));
    }

    public function testOnlySquareImagesOfAtLeast144pxAreInstallIcons(): void
    {
        self::assertSame('512x512', WebAppManifest::iconSizes([512, 512]));
        self::assertSame('144x144', WebAppManifest::iconSizes([144, 144]));
        self::assertNull(WebAppManifest::iconSizes([2915, 1092]));
        self::assertNull(WebAppManifest::iconSizes([64, 64]));
        self::assertNull(WebAppManifest::iconSizes(false));
    }

    public function testManifestUsesDomainOriginThemeAndIcons(): void
    {
        $manifest = WebAppManifest::build('app.example.com', 'Example Company Store', (object) [
            'primary' => '#112233',
            'background' => '#FAFAFA',
        ], [['src' => 'https://api.example.com/app.example.com/files/1/download', 'sizes' => '512x512', 'type' => 'image/png']]);

        self::assertSame('https://app.example.com/', $manifest['start_url']);
        self::assertSame('https://app.example.com/', $manifest['scope']);
        self::assertSame('https://app.example.com/', $manifest['id']);
        self::assertSame('standalone', $manifest['display']);
        self::assertSame('Example Company Store', $manifest['name']);
        self::assertSame('Example', $manifest['short_name']);
        self::assertSame('#112233', $manifest['theme_color']);
        self::assertSame('#FAFAFA', $manifest['background_color']);
        self::assertSame([[
            'src' => 'https://api.example.com/app.example.com/files/1/download',
            'sizes' => '512x512',
            'type' => 'image/png',
            'purpose' => 'any',
        ]], $manifest['icons']);
    }

    public function testMissingThemeAndNameFallBackToSafeDefaults(): void
    {
        $manifest = WebAppManifest::build('app.example.com', ' ', null, []);
        self::assertSame('app.example.com', $manifest['name']);
        self::assertSame('#FFFFFF', $manifest['theme_color']);
        self::assertSame('#FFFFFF', $manifest['background_color']);
        self::assertSame([], $manifest['icons']);
    }

    public function testIconPurposeIsKeptWhenGiven(): void
    {
        $manifest = WebAppManifest::build('erp.example.com', 'Example', null, [
            ['src' => 'https://a/i.png', 'sizes' => '192x192', 'type' => 'image/png'],
            ['src' => 'https://a/m.png', 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'maskable'],
        ]);
        self::assertSame(['any', 'maskable'], array_column($manifest['icons'], 'purpose'));
    }
}
