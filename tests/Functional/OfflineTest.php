<?php

namespace App\Tests\Functional;

use App\History\Entity\Listen;
use App\Library\Entity\FavoriteTrack;
use App\Library\Entity\Track;
use App\Playback\Outside\OutsideTracks;
use App\Playlist\Entity\SmartPlaylist;
use App\Playlist\Smart\SmartSort;
use App\Tests\Support\AppTestCase;

// What a device downloads to listen without a network, and the listens it sends afterwards.
final class OfflineTest extends AppTestCase
{
    private array $files = [];

    protected function tearDown(): void
    {
        array_map(unlink(...), $this->files);

        parent::tearDown();
    }

    public function testDescribesEachListInItsOrder(): void
    {
        $user = $this->user();
        $artist = $this->artist('Daft Punk');
        $album = $this->album($user, 'Discovery', $artist);
        $one = $this->withFile($this->track($user, 'Un', $artist, $album), 'abc');
        $two = $this->withFile($this->track($user, 'Deux', $artist, $album), 'abcde');
        // Its file is lost: nothing to download.
        $lost = $this->track($user, 'Perdu', $artist, $album);
        $playlist = $this->playlist($user, 'Voiture', $two, $one, $lost);
        $this->save(new FavoriteTrack($user, $two));
        // The playlist and the album in memory don't know their tracks yet.
        $this->em()->clear();
        $this->browser->loginUser($user);

        $list = $this->list('playlist', $playlist->getId());
        self::assertSame(['Playlist', 'Voiture'], [$list['kind'], $list['name']]);
        self::assertSame('/playlists/'.$playlist->getId(), $list['page']);

        // In the order of the page.
        $this->browser->request('GET', $list['page']);
        $shown = $this->browser->getCrawler()->filter('.track-list .track-title')->each(fn ($title) => $title->text());
        self::assertSame(array_values(array_diff($shown, ['Perdu'])), array_column($list['tracks'], 'title'));

        $sizes = array_column($list['tracks'], 'size', 'title');
        self::assertSame([3, 5, 200], [$sizes['Un'], $sizes['Deux'], $list['tracks'][0]['duration']]);

        self::assertSame(['Deux'], array_column($this->list('favorites')['tracks'], 'title'));
        self::assertCount(2, $this->list('album', $album->getId())['tracks']);
        self::assertSame('100 % Daft Punk', $this->list('artist', $artist->getId())['name']);
    }

    public function testDescribesOneTrack(): void
    {
        $user = $this->user();
        $track = $this->withFile($this->track($user, 'Seul'), 'abc');
        $discovery = $this->track($user, 'Ailleurs');
        $discovery->passThrough(OutsideTracks::fileUntil());
        $this->withFile($this->save($discovery));
        $lost = $this->track($user, 'Perdu');
        $this->browser->loginUser($user);

        $item = $this->list('track', $track->getId());
        self::assertSame(['Seul', 3, 200], [$item['title'], $item['size'], $item['duration']]);
        self::assertSame('Ailleurs', $this->list('track', $discovery->getId())['title']);

        $this->browser->request('GET', '/library/offline/track/'.$lost->getId());
        self::assertResponseStatusCodeSame(404);
    }

    // A random playlist is drawn again each day: the device keeps its own draw.
    public function testASmartPlaylistIsOnlyForItsOwner(): void
    {
        $user = $this->user();
        $this->withFile($this->track($user));
        $playlist = $this->save((new SmartPlaylist($user))->setName('Au hasard')->setSort(SmartSort::Random));

        $this->browser->loginUser($user);
        self::assertTrue($this->list('smart', $playlist->getId())['fixed']);

        $this->browser->loginUser($this->user('Camille'));
        $this->browser->request('GET', '/library/offline/smart/'.$playlist->getId());
        self::assertResponseStatusCodeSame(404);
    }

    public function testAListenMadeOfflineKeepsItsTimeAndCountsOnce(): void
    {
        $user = $this->user();
        $track = $this->track($user);
        $this->browser->loginUser($user);
        $yesterday = time() - 86400;

        foreach ([1, 2] as $try) {
            self::assertSame(204, $this->postJson('/listens', ['track' => $track->getId(), 'at' => $yesterday, '_token' => $this->playerToken()]));
        }

        [$listen] = $listens = $this->em()->getRepository(Listen::class)->findAll();
        self::assertCount(1, $listens);
        self::assertSame($yesterday, $listen->getListenedAt()->getTimestamp());

        // A device whose clock is ahead: now.
        $this->postJson('/listens', ['track' => $track->getId(), 'at' => time() + 86400, '_token' => $this->playerToken()]);
        self::assertSame(2, $this->howMany(Listen::class));
        self::assertLessThanOrEqual(time(), $this->em()->getRepository(Listen::class)->findOneBy([], ['id' => 'DESC'])->getListenedAt()->getTimestamp());
    }

    private function list(string $kind, int $id = 0): array
    {
        $this->browser->request('GET', "/library/offline/$kind/$id");
        self::assertResponseIsSuccessful();

        return json_decode($this->browser->getResponse()->getContent(), true);
    }

    private function withFile(Track $track, string $content = 'son'): Track
    {
        $folder = self::getContainer()->getParameter('kernel.project_dir').'/var/test-music';
        is_dir($folder) || mkdir($folder, 0777, true);
        file_put_contents($this->files[] = $folder.'/'.$track->getFileName(), $content);

        return $track;
    }
}
