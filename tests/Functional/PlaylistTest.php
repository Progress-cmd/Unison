<?php

namespace App\Tests\Functional;

use App\Playlist\Entity\Playlist;
use App\Tests\Support\AppTestCase;

final class PlaylistTest extends AppTestCase
{
    // The account's own first, and only a few before the rest of the page.
    public function testShowsOnesOwnPlaylistsFirst(): void
    {
        $user = $this->user();
        $other = $this->user('Camille');

        foreach (range(1, 4) as $i) {
            $this->playlist($user, "À moi $i");
        }

        // Changed since: last, all the same.
        foreach (range(1, 3) as $i) {
            $this->playlist($other, "À Camille $i");
        }

        $this->browser->loginUser($user);
        $page = $this->browser->request('GET', '/playlists');
        $names = $page->filter('.playlist-list .playlist-name')->each(fn ($name) => $name->text());

        self::assertCount(7, $names);
        self::assertSame([], array_filter(array_slice($names, 0, 4), fn ($name) => !str_starts_with($name, 'À moi')));
        self::assertCount(2, $page->filter('.playlist-more .playlist-row'));
    }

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
}
