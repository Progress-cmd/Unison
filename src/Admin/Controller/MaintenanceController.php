<?php

namespace App\Admin\Controller;

use App\Admin\Maintenance\CookiesFile;
use App\Admin\Maintenance\MediaCheck;
use App\Import\Message\RepairTrack;
use App\Import\Service\YtDlpClient;
use App\Library\Message\FindArtistPicture;
use App\Library\Message\FindTrackGenre;
use App\Library\Message\MeasureLoudness;
use App\Library\Message\MeasureMood;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Messenger\MessageBusInterface;
use Symfony\Component\Routing\Attribute\Route;

// The health of the files (audio, covers), yt-dlp's version and the YouTube cookies.
final class MaintenanceController extends AbstractController
{
    // Past this age, yt-dlp may no longer keep up with YouTube's changes.
    private const YTDLP_OLD_DAYS = 45;

    // The page comes at once: the files (every cover opened to check it) and yt-dlp's version
    // (yt-dlp started) arrive after, each in its frame.
    #[Route('/admin/maintenance', name: 'app_admin_maintenance')]
    public function index(CookiesFile $cookiesFile): Response
    {
        return $this->render('admin/maintenance.html.twig', [
            'cookies' => $cookiesFile->status(),
        ]);
    }

    #[Route('/admin/maintenance/files', name: 'app_admin_maintenance_files', methods: ['GET'])]
    public function files(MediaCheck $mediaCheck): Response
    {
        $report = $mediaCheck->report();

        return $this->render('admin/_maintenance_files.html.twig', [
            'report' => $report,
            'nbToRepair' => count($mediaCheck->tracksToRepair($report)) + count($report['artistsWithoutPicture']) + count($report['tracksWithoutGenre']) + count($report['tracksWithoutLoudness']) + count($report['tracksWithoutMood']),
        ]);
    }

    #[Route('/admin/maintenance/ytdlp', name: 'app_admin_maintenance_ytdlp', methods: ['GET'])]
    public function ytDlp(YtDlpClient $ytDlpClient): Response
    {
        $version = $ytDlpClient->version();
        $released = $version ? \DateTimeImmutable::createFromFormat('!Y.m.d', substr($version, 0, 10)) : false;
        $age = $released ? $released->diff(new \DateTimeImmutable('today'))->days : null;

        return $this->render('admin/_maintenance_ytdlp.html.twig', [
            'ytDlpVersion' => $version,
            'ytDlpAge' => $age,
            'ytDlpOld' => null !== $age && $age > self::YTDLP_OLD_DAYS,
        ]);
    }

    // Albums first, at once (the cover of one of their tracks, already here), then each damaged
    // track to the worker, which downloads what's missing.
    #[Route('/admin/maintenance/repair', name: 'app_admin_maintenance_repair', methods: ['POST'])]
    public function repair(Request $request, MediaCheck $mediaCheck, MessageBusInterface $bus, EntityManagerInterface $em): Response
    {
        $this->checkToken($request, 'maintenance_repair');

        $report = $mediaCheck->report();
        $broken = array_flip(array_map(fn ($track) => $track->getId(), $report['brokenCovers']));

        foreach ($report['brokenAlbumCovers'] as $album) {
            foreach ($album->getTracks() as $track) {
                if (!isset($broken[$track->getId()]) && null !== $track->getCover()) {
                    $album->setCover($track->getCover());
                    break;
                }
            }
        }

        $em->flush();

        $tracks = $mediaCheck->tracksToRepair($report);

        foreach ($tracks as $track) {
            $bus->dispatch(new RepairTrack($track->getId(), $track->getSourceUrl()));
        }

        foreach ($report['artistsWithoutPicture'] as $artist) {
            $bus->dispatch(new FindArtistPicture($artist->getId()));
        }

        foreach ($report['tracksWithoutLoudness'] as $track) {
            $bus->dispatch(new MeasureLoudness($track->getId()));
        }

        foreach ($report['tracksWithoutMood'] as $track) {
            $bus->dispatch(new MeasureMood($track->getId()));
        }

        foreach ($report['tracksWithoutGenre'] as $track) {
            $bus->dispatch(new FindTrackGenre($track->getId()));
        }

        $done = array_filter([
            $tracks ? sprintf('%d titre%s en réparation', count($tracks), count($tracks) > 1 ? 's' : '') : null,
            ($n = count($report['artistsWithoutPicture'])) ? sprintf('%d photo%s d\'artiste à chercher', $n, $n > 1 ? 's' : '') : null,
            ($n = count($report['tracksWithoutLoudness'])) ? sprintf('%d volume%s à mesurer', $n, $n > 1 ? 's' : '') : null,
            ($n = count($report['tracksWithoutMood'])) ? sprintf('%d ambiance%s à mesurer', $n, $n > 1 ? 's' : '') : null,
            // iTunes takes one search every 3.5 s: about 17 titles a minute.
            ($n = count($report['tracksWithoutGenre'])) ? sprintf('%d genre%s à chercher (environ %d min)', $n, $n > 1 ? 's' : '', max(1, (int) ceil($n / 17))) : null,
        ]);

        $this->addFlash('success', $done
            ? ucfirst(implode(', ', $done)).' : le worker s\'en occupe. Les échecs arrivent sur la page Erreurs.'
            : 'Rien à réparer.');

        return $this->redirectToRoute('app_admin_maintenance');
    }

    #[Route('/admin/maintenance/orphans', name: 'app_admin_maintenance_orphans', methods: ['POST'])]
    public function deleteOrphans(Request $request, MediaCheck $mediaCheck): Response
    {
        $this->checkToken($request, 'maintenance_orphans');

        $deleted = $mediaCheck->deleteOrphans();
        $size = $deleted['bytes'] >= 1048576
            ? number_format($deleted['bytes'] / 1048576, 1, ',', ' ').' Mo'
            : number_format($deleted['bytes'] / 1024, 0, ',', ' ').' Ko';

        $this->addFlash('success', sprintf('%d fichier%s supprimé%s, %s libérés.', $deleted['files'], $deleted['files'] > 1 ? 's' : '', $deleted['files'] > 1 ? 's' : '', $size));

        return $this->redirectToRoute('app_admin_maintenance');
    }

    #[Route('/admin/maintenance/cookies', name: 'app_admin_maintenance_cookies', methods: ['POST'])]
    public function uploadCookies(Request $request, CookiesFile $cookiesFile): Response
    {
        $this->checkToken($request, 'maintenance_cookies');

        $file = $request->files->get('cookies');

        if (null === $file || !$file->isValid()) {
            $this->addFlash('error', 'Choisis le fichier cookies.txt à envoyer.');
        } elseif ($file->getSize() > 1048576) {
            $this->addFlash('error', 'Fichier trop gros pour un fichier de cookies (1 Mo au plus).');
        } else {
            try {
                $count = $cookiesFile->replace($file);
                $this->addFlash('success', sprintf('Cookies remplacés (%d). yt-dlp s\'en sert dès le prochain import.', $count));
            } catch (\InvalidArgumentException $e) {
                $this->addFlash('error', $e->getMessage());
            }
        }

        return $this->redirectToRoute('app_admin_maintenance');
    }

    #[Route('/admin/maintenance/cookies/delete', name: 'app_admin_maintenance_cookies_delete', methods: ['POST'])]
    public function deleteCookies(Request $request, CookiesFile $cookiesFile): Response
    {
        $this->checkToken($request, 'maintenance_cookies_delete');

        $cookiesFile->remove();
        $this->addFlash('success', 'Cookies retirés : yt-dlp travaille sans compte.');

        return $this->redirectToRoute('app_admin_maintenance');
    }

    private function checkToken(Request $request, string $id): void
    {
        if (!$this->isCsrfTokenValid($id, $request->getPayload()->getString('_csrf_token'))) {
            throw $this->createAccessDeniedException('Jeton CSRF invalide.');
        }
    }
}
