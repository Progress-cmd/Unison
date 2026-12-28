<?php

namespace App\Tests\Support;

use App\Account\Entity\User;
use App\Library\Entity\Album;
use App\Library\Entity\Artist;
use App\Library\Entity\Genre;
use App\Library\Entity\Track;
use App\Playlist\Entity\Playlist;
use App\Playlist\Entity\PlaylistTrack;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Bundle\FrameworkBundle\KernelBrowser;
use Symfony\Bundle\FrameworkBundle\Test\WebTestCase;
use Symfony\Component\BrowserKit\Cookie;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;

// A browser, and what it takes to fill an empty Unison.
abstract class AppTestCase extends WebTestCase
{
    protected const PASSWORD = 'mot-de-passe-de-test';

    protected KernelBrowser $browser;
    private int $made = 0;

    protected function setUp(): void
    {
        // As a browser does: the forms' tokens are checked against it (csrf.yaml).
        // An address of its own, so that failed logins don't add up from one test to the next.
        $this->browser = self::createClient(server: [
            'HTTP_ORIGIN' => 'http://localhost',
            'REMOTE_ADDR' => implode('.', [10, random_int(0, 255), random_int(0, 255), random_int(1, 254)]),
        ]);
    }

    protected function em(): EntityManagerInterface
    {
        return self::getContainer()->get(EntityManagerInterface::class);
    }

    /** @param class-string $class */
    protected function howMany(string $class, array $criteria = []): int
    {
        return $this->em()->getRepository($class)->count($criteria);
    }

    protected function user(string $name = 'Alex', bool $admin = false): User
    {
        $user = (new User())->setEmail(strtolower($name).'@example.org')->setUsername($name)->setRoles($admin ? ['ROLE_ADMIN'] : []);
        $user->setPassword(self::getContainer()->get(UserPasswordHasherInterface::class)->hashPassword($user, self::PASSWORD));

        return $this->save($user);
    }

    protected function track(User $user, string $title = 'Titre', ?Artist $artist = null, ?Album $album = null, ?Genre $genre = null, int $duration = 200): Track
    {
        $n = ++$this->made;
        $track = (new Track())
            ->setTitle($title)
            ->setDuration($duration)
            ->setFileName("test-$n.m4a")
            ->setSourceUrl("https://www.youtube.com/watch?v=test-$n")
            ->setAlbum($album)
            ->setAddedBy($user);

        $track->addArtist($artist ?? $this->artist("Artiste $n"));

        if ($genre) {
            $track->addGenre($genre);
        }

        return $this->save($track);
    }

    protected function artist(string $name): Artist
    {
        return $this->save((new Artist())->setName($name));
    }

    protected function genre(string $name): Genre
    {
        return $this->save((new Genre())->setName($name));
    }

    protected function album(User $user, string $title, Artist $artist): Album
    {
        $album = (new Album())->setTitle($title)->setSourceUrl('https://www.youtube.com/playlist?list=test-'.++$this->made)->setAddedBy($user);
        $album->addArtist($artist);

        return $this->save($album);
    }

    protected function playlist(User $user, string $name, Track ...$tracks): Playlist
    {
        $playlist = $this->save((new Playlist($user))->setName($name));

        foreach (array_values($tracks) as $i => $track) {
            $this->save((new PlaylistTrack($user))->setPlaylist($playlist)->setTrack($track)->setPosition($i + 1));
        }

        return $playlist;
    }

    /**
     * @template T of object
     *
     * @param T $entity
     *
     * @return T
     */
    protected function save(object $entity): object
    {
        $this->em()->persist($entity);
        $this->em()->flush();

        return $entity;
    }

    protected function logIn(User $user, string $password = self::PASSWORD): void
    {
        $this->browser->request('GET', '/login');
        $this->browser->submitForm('Se connecter', ['_username' => $user->getEmail(), '_password' => $password]);
    }

    // What assets/csrf_token.js does: the token in the request and in a cookie.
    protected function playerToken(): string
    {
        $token = bin2hex(random_bytes(12));
        $this->browser->getCookieJar()->set(new Cookie('csrf-token_'.$token, 'csrf-token'));

        return $token;
    }

    protected function postJson(string $url, array $data): int
    {
        $this->browser->jsonRequest('POST', $url, $data);

        return $this->browser->getResponse()->getStatusCode();
    }
}
