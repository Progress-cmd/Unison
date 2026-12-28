<?php

namespace App\Tests\Functional;

use App\Playlist\Entity\Playlist;
use App\Tests\Support\AppTestCase;

final class PlaylistTest extends AppTestCase
{
    public function testCreatesAPlaylist(): void
    {
        $this->browser->loginUser($this->user());
        $crawler = $this->browser->request('GET', '/playlists');
        $form = $crawler->filter('form[name=playlist]')->form(['playlist[name]' => 'Voiture']);
        $this->browser->submit($form);

        self::assertResponseRedirects('/playlists');
        self::assertSame(1, $this->howMany(Playlist::class, ['name' => 'Voiture']));
    }

    // Everyone can listen to it and add to it, only its owner renames or deletes it.
    public function testOnlyTheOwnerEditsIt(): void
    {
        $playlist = $this->playlist($this->user('Camille'), 'À moi');
        $this->browser->loginUser($this->user());

        $this->browser->request('GET', "/playlists/{$playlist->getId()}");
        self::assertResponseIsSuccessful();
        $this->browser->request('GET', "/playlists/{$playlist->getId()}/edit");
        self::assertResponseStatusCodeSame(403);
    }

    public function testSavesTheQueueInItsOrder(): void
    {
        $user = $this->user();
        [$a, $b, $c] = [$this->track($user, 'A')->getId(), $this->track($user, 'B')->getId(), $this->track($user, 'C')->getId()];
        $this->browser->loginUser($user);

        // « C » queued twice, and a track deleted since.
        self::assertSame(201, $this->saveQueue('  Ma file ', [$c, $a, $c, 999999, $b]));

        $this->em()->clear();
        $playlist = $this->em()->getRepository(Playlist::class)->findOneBy(['name' => 'Ma file']);
        self::assertSame(['C', 'A', 'B'], $playlist->getPlaylistTracks()->map(fn ($item) => $item->getTrack()->getTitle())->getValues());
    }

    public function testRefusesAQueueWithoutNameOrTracks(): void
    {
        $user = $this->user();
        $track = $this->track($user)->getId();
        $this->browser->loginUser($user);

        self::assertSame(422, $this->saveQueue(' ', [$track]));
        self::assertSame(422, $this->saveQueue(str_repeat('é', 51), [$track]));
        self::assertSame(422, $this->saveQueue('Vide', []));
        self::assertSame(0, $this->howMany(Playlist::class));
    }

    private function saveQueue(string $name, array $tracks): int
    {
        return $this->postJson('/playlists/from-queue', ['name' => $name, 'tracks' => $tracks, '_token' => $this->playerToken()]);
    }
}
