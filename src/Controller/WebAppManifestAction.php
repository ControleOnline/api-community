<?php

namespace App\Controller;

use App\Service\DomainThemeBinding;
use App\Service\WebAppIcon;
use App\Service\WebAppManifest;
use ControleOnline\Entity\File;
use ControleOnline\Entity\People;
use ControleOnline\Service\FileService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Public web app manifest of a domain (app-community#1899): GET /pwa/manifest.webmanifest?domain=<host>.
 * The web app injects <link rel="manifest"> pointing here, so each tenant domain installs with its
 * own name, colors and icon. Icons use the public, domain-prefixed download path so the browser can
 * fetch them without headers. A company without a square image gets GET /pwa/icon.png?domain=<host>,
 * rendered from its logo or initial: a manifest without a square icon is never installable.
 */
final class WebAppManifestAction
{
    public function __construct(
        private EntityManagerInterface $manager,
        private FileService $files,
        #[Autowire('%kernel.project_dir%')] private string $projectDir = '',
    ) {}

    #[Route('/pwa/manifest.webmanifest', methods: ['GET'])]
    public function __invoke(Request $request): Response
    {
        $host = WebAppManifest::normalizeHost($request->query->get('domain'));
        if ($host === null) return new JsonResponse(['error' => 'Invalid domain.'], Response::HTTP_BAD_REQUEST);

        [$domain] = DomainThemeBinding::resolve($this->manager, $host);
        $company = $domain?->getPeople();
        if (!$company) return new JsonResponse(['error' => 'Unknown domain.'], Response::HTTP_NOT_FOUND);

        $manifest = WebAppManifest::build(
            $host,
            (string) ($company->getAlias() ?: $company->getName()),
            $domain->getTheme()?->getColors(),
            $this->icons($company, $host, $request),
        );

        $response = new JsonResponse($manifest);
        $response->headers->set('Content-Type', 'application/manifest+json');
        $response->setPublic();
        $response->setMaxAge(3600);
        return $response;
    }

    #[Route('/pwa/icon.png', methods: ['GET'])]
    public function icon(Request $request): Response
    {
        $host = WebAppManifest::normalizeHost($request->query->get('domain'));
        if ($host === null) return new JsonResponse(['error' => 'Invalid domain.'], Response::HTTP_BAD_REQUEST);

        [$domain] = DomainThemeBinding::resolve($this->manager, $host);
        $company = $domain?->getPeople();
        if (!$company) return new JsonResponse(['error' => 'Unknown domain.'], Response::HTTP_NOT_FOUND);

        $logo = null;
        foreach (['icon', 'logo'] as $mediaType) {
            $logo = $this->publicMedia($company, $mediaType);
            if ($logo) break;
        }
        $name = (string) ($company->getAlias() ?: $company->getName());
        $theme = WebAppManifest::build($host, $name, $domain->getTheme()?->getColors(), [])['theme_color'];
        $png = WebAppIcon::render(
            $logo?->getContent(true),
            $name,
            $theme,
            $this->projectDir . '/vendor/dompdf/dompdf/lib/fonts/DejaVuSans-Bold.ttf',
            WebAppIcon::normalizeSize($request->query->get('size')),
            $request->query->getBoolean('maskable'),
        );

        $response = new Response($png, Response::HTTP_OK, ['Content-Type' => 'image/png']);
        $response->setPublic();
        $response->setMaxAge(86400);
        return $response;
    }

    private function publicMedia(People $company, string $mediaType): ?File
    {
        $url = $this->files->getPeopleMediaFileUrl($company, $mediaType);
        $file = isset($url['id']) ? $this->manager->find(File::class, $url['id']) : null;
        return $file instanceof File && $file->isPublic() ? $file : null;
    }

    /** Main icon plus the 192x192 and maskable 512x512 entries Chrome/Android require to offer the install. */
    private function icons(People $company, string $host, Request $request): array
    {
        $icons = $this->mainIcons($company, $host, $request);
        $version = $icons[0]['version'];
        $icons = array_map(static fn(array $icon) => array_diff_key($icon, ['version' => 1]), $icons);
        $generated = static fn(int $size, bool $maskable) => [
            'src' => 'https://' . $request->getHttpHost() . '/pwa/icon.png?' . http_build_query(array_filter([
                'domain' => $host,
                'v' => $version,
                'size' => $size,
                'maskable' => $maskable ? 1 : null,
            ])),
            'sizes' => $size . 'x' . $size,
            'type' => 'image/png',
            'purpose' => $maskable ? 'maskable' : 'any',
        ];

        return [...$icons, $generated(192, false), $generated(512, true)];
    }

    private function mainIcons(People $company, string $host, Request $request): array
    {
        $version = 'initial';
        foreach (['icon', 'logo'] as $mediaType) {
            $file = $this->publicMedia($company, $mediaType);
            if (!$file) continue;
            if ($version === 'initial') $version = (string) $file->getId();

            // Wide logos are not install icons: only a square image of at least 144px is used as it is.
            $size = @getimagesizefromstring($file->getContent(true));
            $sizes = WebAppManifest::iconSizes($size);
            if ($sizes === null) continue;

            return [[
                'src' => 'https://' . $request->getHttpHost() . '/' . rawurlencode($host) . '/files/' . $file->getId() . '/download',
                'sizes' => $sizes,
                'type' => $size['mime'] ?? null,
                'version' => $version,
            ]];
        }

        return [[
            // The version changes with the media, so a new logo is not hidden by the browser cache.
            'src' => 'https://' . $request->getHttpHost() . '/pwa/icon.png?' . http_build_query(['domain' => $host, 'v' => $version]),
            'sizes' => WebAppIcon::SIZE . 'x' . WebAppIcon::SIZE,
            'type' => 'image/png',
            'version' => $version,
        ]];
    }
}
