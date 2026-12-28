<?php

namespace App\Shared\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\Asset\Packages;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

// What lets a phone or a computer install Unison as an app: its icon on the home screen, and its
// own window without the browser's bars. Open to all (security.yaml): browsers ask for it without
// their cookies.
final class ManifestController extends AbstractController
{
    #[Route('/manifest.webmanifest', name: 'app_manifest', methods: ['GET'])]
    public function __invoke(Packages $assets): Response
    {
        $icon = fn (string $file, string $size, string $purpose = 'any') => [
            'src' => $assets->getUrl('images/icons/'.$file),
            'sizes' => $size,
            'type' => 'image/png',
            'purpose' => $purpose,
        ];
        // The long press on the icon.
        $shortcut = fn (string $name, string $route) => [
            'name' => $name,
            'url' => $this->generateUrl($route),
            'icons' => [$icon('icon-192.png', '192x192')],
        ];

        return new JsonResponse([
            'id' => '/',
            'name' => 'Unison',
            'short_name' => 'Unison',
            'description' => 'Ta musique, partagée avec tes proches.',
            'lang' => 'fr',
            'start_url' => $this->generateUrl('app_home'),
            'scope' => '/',
            'display' => 'standalone',
            // The screen shown while it opens (--color-bg, tokens.css).
            'background_color' => '#f8f7f5',
            'theme_color' => '#f8f7f5',
            'categories' => ['music'],
            'icons' => [
                $icon('icon-192.png', '192x192'),
                $icon('icon-512.png', '512x512'),
                $icon('icon-512-maskable.png', '512x512', 'maskable'),
            ],
            'shortcuts' => [
                $shortcut('Favoris', 'app_favorites'),
                $shortcut('Playlists', 'app_playlists'),
                $shortcut('Ajouter de la musique', 'app_import'),
            ],
        ], headers: ['Content-Type' => 'application/manifest+json']);
    }
}
