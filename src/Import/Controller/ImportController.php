<?php

namespace App\Import\Controller;

use App\Account\Entity\User;
use App\Admin\Entity\ErrorReport;
use App\Admin\Entity\SearchTiming;
use App\Admin\Enum\ErrorSource;
use App\Import\Entity\ImportJob;
use App\Import\Form\ImportType;
use App\Import\Repository\ImportJobRepository;
use App\Import\Service\ImportLauncher;
use App\Import\Service\SharedLink;
use App\Import\Service\TitleCleaner;
use App\Import\Service\YouTubeMusicSearch;
use App\Import\Service\YouTubeOEmbed;
use App\Import\Spotify\SpotifyLink;
use App\Library\Entity\Track;
use App\Library\Repository\AlbumRepository;
use App\Library\Repository\FavoriteTrackRepository;
use App\Library\Repository\MergedSourceRepository;
use App\Library\Repository\TrackRepository;
use App\Library\Search\LibrarySearch;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Attribute\CurrentUser;
use Symfony\UX\Turbo\TurboBundle;

final class ImportController extends AbstractController
{
    private const WATCH_URL = 'https://www.youtube.com/watch?v=';
    private const PLAYLIST_URL = 'https://www.youtube.com/playlist?list=';

    #[Route('/import', name: 'app_import')]
    public function index(Request $request, ImportLauncher $importLauncher, #[CurrentUser] User $user, EntityManagerInterface $em, YouTubeOEmbed $youTubeOEmbed, LibrarySearch $librarySearch, FavoriteTrackRepository $favoriteTrackRepository, ImportJobRepository $importJobRepository, TitleCleaner $titleCleaner, TrackRepository $trackRepository, MergedSourceRepository $mergedSourceRepository, AlbumRepository $albumRepository): Response
    {
        $form = $this->createForm(ImportType::class);

        $form->handleRequest($request);

        if ($form->isSubmitted() && $form->isValid()) {
            $urls = $form->get('urls')->getData();

            $jobs = [];

            foreach ($urls as $url) {
                $job = new ImportJob($url, $user);

                $job->setTitle($youTubeOEmbed->fetchTitle($url));

                $em->persist($job);

                $jobs[] = $job;

            }
            $em->flush();

            foreach ($jobs as $job) {
                $importLauncher->launch($job);
            }

            $this->addFlash('success', 'Imports ajoutés à la file d\'attente.');

            return $this->redirectToRoute('app_import');
        }

        // Only the search just sent (« q » in the address): opened from the menu, the page starts
        // empty instead of running the last search again.
        $query = trim($request->query->getString('q'));

        // From another app (ManifestController): YouTube puts the link in the text. Pasted in the search,
        // it means the same.
        $sent = trim(implode(' ', array_map($request->query->getString(...), ['share_url', 'share_text', 'share_title'])));
        $spotify = SpotifyLink::find($sent.' '.$query);

        if ($spotify) {
            return 'playlist' === $spotify['kind']
                ? $this->redirectToRoute('app_import_spotify', ['code' => $spotify['code']])
                : $this->redirectToRoute('app_import_spotify_search', $spotify);
        }

        $link = SharedLink::find($sent.' '.$query);
        $shared = null;

        if ($link) {
            $query = '';
            $track = $link['playlist'] ? null : $trackRepository->findOneBy(['sourceUrl' => $link['url']]) ?? $mergedSourceRepository->findTrack($link['url']);
            $album = $link['playlist'] ? $albumRepository->findOneBy(['sourceUrl' => $link['url']]) : null;
            $about = $track || $album ? [] : $youTubeOEmbed->fetch($link['url']);
            $shared = [
                'track' => $track,
                'album' => $album,
                'item' => $link + [
                    'title' => isset($about['title']) ? ($link['playlist'] ? $about['title'] : $titleCleaner->clean($about['title'])->title) : ($link['playlist'] ? 'Playlist YouTube' : 'Vidéo YouTube'),
                    'author' => $about['author_name'] ?? null,
                    'thumbnail' => $about['thumbnail_url'] ?? null,
                ],
                'queuedUrls' => $importJobRepository->findPendingUrls($user, [$link['url']]),
            ];
        }

        $results = [];
        $approximate = false;

        if ('' !== $query) {
            $matches = $librarySearch->trackIds($query);
            $results = $librarySearch->load(Track::class, array_slice($matches->ids, 0, 20));
            $approximate = $matches->approximate;
        }

        return $this->render('import/index.html.twig', [
            'form' => $form,
            'q' => $query,
            'shared' => $shared,
            'sharedNothing' => '' !== $sent && !$link,
            'results' => $results,
            'approximate' => $approximate,
            'favoriteIds' => $favoriteTrackRepository->findTrackIds($user),
        ]);
    }

    #[Route('/import/jobs', name: 'app_import_jobs')]
    public function jobs(ImportJobRepository $importJobRepository, #[CurrentUser] User $user): Response
    {
        return $this->render('import/_jobs.html.twig', [
            'jobs' => $importJobRepository->findRecentFor($user),
        ]);
    }

    #[Route('/import/youtube', name: 'app_import_youtube')]
    public function youtube(Request $request, EntityManagerInterface $em, #[CurrentUser] User $user, ImportJobRepository $importJobRepository, TitleCleaner $titleCleaner, YouTubeMusicSearch $youTubeMusicSearch, TrackRepository $trackRepository, MergedSourceRepository $mergedSourceRepository, AlbumRepository $albumRepository): Response
    {
        $query = trim($request->query->getString('q'));

        $startTime = microtime(true);

        try {
            $results = $youTubeMusicSearch->search($query);
            $albums = $youTubeMusicSearch->searchAlbums($query);
        } catch (\RuntimeException $e) {
            $error = new ErrorReport(ErrorSource::YouTubeMusic, $e->getPrevious()?->getMessage() ?? $e->getMessage(), mb_substr($query, 0, 255), null);

            $em->persist(new SearchTiming((int) round((microtime(true) - $startTime) * 1000), true));

            $em->persist($error);
            $em->flush();

            return $this->render('import/_youtube.html.twig', [
                'error' => true,
            ]);
        }

        $em->persist(new SearchTiming((int) round((microtime(true) - $startTime) * 1000), false));
        $em->flush();

        $urls = array_column($results, 'url');
        $existingUrlsTrack = [...$trackRepository->findExistingSourceUrls($urls), ...$mergedSourceRepository->findExistingSourceUrls($urls)];
        $existingUrlsAlbum = $albumRepository->findExistingSourceUrls(array_column($albums, 'url'));

        $results = array_filter($results, fn (array $result) => !in_array($result['url'], $existingUrlsTrack, true));
        $albums = array_filter($albums, fn (array $album) => !in_array($album['url'], $existingUrlsAlbum, true));

        $queuedUrls = $importJobRepository->findPendingUrls($user, array_merge(array_column($results, 'url'), array_column($albums, 'url')));

        foreach ($results as $key => $result) {
            $results[$key]['title'] = $titleCleaner->clean($result['title'])->title;
        }

        return $this->render('import/_youtube.html.twig', [
            'results' => $results,
            'albums' => $albums,
            'queuedUrls' => $queuedUrls,
        ]);
    }

    #[Route('/import/youtube/add', name: 'app_import_youtube_add', methods: ['POST'])]
    public function add(Request $request, ImportLauncher $importLauncher, #[CurrentUser] User $user, EntityManagerInterface $em): Response
    {
        if (!$this->isCsrfTokenValid('import_youtube', $request->request->getString('_csrf_token'))) {
            throw $this->createAccessDeniedException('Jeton CSRF invalide.');
        }

        $url = $request->request->getString('url');
        $title = $request->request->getString('title');

        if (str_starts_with($url, self::WATCH_URL)) {
            $prefix = self::WATCH_URL;
        } elseif (str_starts_with($url, self::PLAYLIST_URL)) {
            $prefix = self::PLAYLIST_URL;
        } else {
            throw new BadRequestHttpException('Lien YouTube invalide.');
        }

        $job = new ImportJob($url, $user);

        $job->setTitle($title);

        $em->persist($job);
        $em->flush();

        $importLauncher->launch($job);

        $request->setRequestFormat(TurboBundle::STREAM_FORMAT);

        return $this->render('import/youtube_add.stream.html.twig', [
            'id' => substr($url, strlen($prefix)),
        ]);
    }
}
