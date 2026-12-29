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
}
