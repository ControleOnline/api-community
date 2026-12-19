<?php

namespace App\Service;

/**
 * Pure builder of the per-domain web app manifest (PWA). The web build is served from one document
 * root shared by many tenant domains, so the manifest comes from the API: name from the company of
 * the domain, colors from the domain theme and the company icon. Covered by tests/Pwa/WebAppManifestTest.php.
 */
final class WebAppManifest
{
    private const HOST_PATTERN = '/^(?=.{1,253}$)([a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)(\.[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?)*(?::\d{1,5})?$/';
    private const SHORT_NAME_LIMIT = 12;
    private const MIN_ICON_SIZE = 144;

    /** Lowercase host (with optional port) or null when the value is not a plain host name. */
    public static function normalizeHost(mixed $value): ?string
    {
        if (!is_string($value)) return null;
        $host = strtolower(trim($value));
        if (preg_match('#^[a-z][a-z0-9+.-]*://#', $host)) {
            $parsed = parse_url($host);
            $host = ($parsed['host'] ?? '') . (isset($parsed['port']) ? ':' . $parsed['port'] : '');
        }
        return preg_match(self::HOST_PATTERN, $host) === 1 ? $host : null;
    }

    /** #RRGGBB (alpha dropped) or null: manifest colors must be opaque CSS colors. */
    public static function normalizeColor(mixed $value): ?string
    {
        if (!is_string($value)) return null;
        $color = strtoupper(trim($value));
        if (preg_match('/^#([0-9A-F]{3})$/', $color, $m)) {
            return '#' . implode('', array_map(static fn($c) => $c . $c, str_split($m[1])));
        }
        if (preg_match('/^#([0-9A-F]{6})(?:[0-9A-F]{2})?$/', $color, $m)) return '#' . $m[1];
        return null;
    }

    /**
     * "WxH" when the image can be an install icon (square, at least 144px, as browsers require), else null.
     * @param array{0?: int, 1?: int}|false|null $size result of getimagesize*()
     */
    public static function iconSizes(array|false|null $size): ?string
    {
        $width = (int) ($size[0] ?? 0);
        $height = (int) ($size[1] ?? 0);
        return $width >= self::MIN_ICON_SIZE && $width === $height ? $width . 'x' . $height : null;
    }

    public static function shortName(string $name): string
    {
        if (mb_strlen($name) <= self::SHORT_NAME_LIMIT) return $name;
        $first = trim((string) preg_split('/\s+/', $name)[0]);
        return $first !== '' && mb_strlen($first) <= self::SHORT_NAME_LIMIT ? $first : mb_substr($name, 0, self::SHORT_NAME_LIMIT);
    }

    /**
     * @param array<string, mixed>|object|null $colors theme colors of the domain
     * @param list<array{src: string, sizes?: string, type?: string, purpose?: string}> $icons
     */
    public static function build(string $host, string $name, array|object|null $colors, array $icons): array
    {
        $colors = (array) ($colors ?? []);
        $origin = (str_starts_with($host, 'localhost') ? 'http://' : 'https://') . $host . '/';
        $name = trim($name) !== '' ? trim($name) : $host;
        $theme = self::normalizeColor($colors['primary'] ?? null) ?? '#FFFFFF';
        $background = self::normalizeColor($colors['background'] ?? $colors['pageBackground'] ?? null) ?? '#FFFFFF';

        return [
            // Absolute: the manifest is served by the API (another origin), and start_url/scope must
            // belong to the origin of the page.
            'id' => $origin,
            'name' => $name,
            'short_name' => self::shortName($name),
            'start_url' => $origin,
            'scope' => $origin,
            'display' => 'standalone',
            'theme_color' => $theme,
            'background_color' => $background,
            'icons' => array_values(array_map(static fn(array $icon) => array_filter([
                'src' => $icon['src'],
                'sizes' => $icon['sizes'] ?? 'any',
                'type' => $icon['type'] ?? null,
                'purpose' => $icon['purpose'] ?? 'any',
            ], static fn($value) => $value !== null && $value !== ''), $icons)),
        ];
    }
}
