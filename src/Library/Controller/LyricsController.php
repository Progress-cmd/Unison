<?php

namespace App\Library\Controller;

use App\Library\Entity\Track;
use App\Library\Lyrics\Kind;
use App\Library\Lyrics\Lrc;
use App\Library\Lyrics\TrackLyrics;
use App\Library\Passing\WithPassingTracks;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class LyricsController extends AbstractController
{
    // For the player (assets/player/lyrics.js), which also keeps them with the tracks downloaded.
    #[WithPassingTracks]
    #[Route('/tracks/{id}/lyrics', name: 'app_track_lyrics', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function __invoke(Request $request, Track $track, TrackLyrics $trackLyrics): Response
    {
        // LRCLIB can take seconds: the other requests of this browser don't wait behind this one.
        $request->getSession()->save();

        try {
            $found = $trackLyrics->of($track);
        } catch (\RuntimeException) {
            return $this->json(['error' => 'Paroles indisponibles pour l\'instant.'], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        $lines = match ($found->kind) {
            Kind::Synced => Lrc::parse($found->words),
            Kind::Text => array_map(fn (string $line) => ['text' => trim($line)], preg_split('/\R/', trim($found->words))),
            default => [],
        };

        // Times nobody can read: no lyrics.
        return $this->json(['kind' => $lines || Kind::Instrumental === $found->kind ? $found->kind->value : Kind::None->value, 'lines' => $lines]);
    }
}
