<?php

namespace App\Controller;

use App\Service\DomainThemeBinding;
use App\Service\WebAppManifest;
use ControleOnline\Entity\File;
use ControleOnline\Entity\People;
use ControleOnline\Service\FileService;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Public web app manifest of a domain (app-community#1899): GET /pwa/manifest.webmanifest?domain=<host>.
 * The web app injects <link rel="manifest"> pointing here, so each tenant domain installs with its
 * own name, colors and icon. Icons use the public, domain-prefixed download path so the browser can
 * fetch them without headers.
 */
final class WebAppManifestAction
{
    public function __construct(private EntityManagerInterface $manager, private FileService $files) {}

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

    private function icons(People $company, string $host, Request $request): array
    {
        foreach (['icon', 'logo'] as $mediaType) {
            $url = $this->files->getPeopleMediaFileUrl($company, $mediaType);
            $file = isset($url['id']) ? $this->manager->find(File::class, $url['id']) : null;
            if (!$file instanceof File || !$file->isPublic()) continue;

            // Wide logos are not install icons: only a square image of at least 144px is used.
            $size = @getimagesizefromstring($file->getContent(true));
            $sizes = WebAppManifest::iconSizes($size);
            if ($sizes === null) continue;

            return [[
                'src' => 'https://' . $request->getHttpHost() . '/' . rawurlencode($host) . '/files/' . $file->getId() . '/download',
                'sizes' => $sizes,
                'type' => $size['mime'] ?? null,
            ]];
        }
        return [];
    }
}
