<?php

namespace App\Tests\Functional;

use App\History\Entity\Listen;
use App\Import\Exception\TrackAlreadyImportedException;
use App\Import\Service\TrackImporter;
use App\Library\Duplicate\Duplicates;
use App\Library\Entity\Album;
use App\Library\Entity\FavoriteTrack;
use App\Library\Entity\MergedSource;
use App\Library\Entity\Track;
use App\Library\Service\TrackMerger;
use App\Playback\Entity\PlaybackState;
use App\Playlist\Entity\PlaylistTrack;
use App\Tests\Support\AppTestCase;

final class DuplicateTest extends AppTestCase
{
    public function testMergesFromThePage(): void
    {
        $admin = $this->user(admin: true);
        $artist = $this->artist('Linkin Park');
        $single = $this->track($admin, 'Faint', $artist);
        $kept = $this->track($admin, 'Faint', $artist, $this->album($admin, 'Meteora', $artist));
        [$singleId, $keptId] = [$single->getId(), $kept->getId()];
        $this->save((new Listen())->setUser($admin)->setTrack($single));

        $this->browser->loginUser($admin);
        self::assertStringContainsString('1 doublon possible', $this->browser->request('GET', '/admin/content')->text());

        $form = $this->browser->request('GET', '/admin/content/duplicates')->selectButton('Fusionner')->form();
        self::assertSame((string) $keptId, $form['keep']->getValue(), 'Celui de l\'album est proposé.');
        $this->browser->submit($form);

        self::assertResponseRedirects('/admin/content/duplicates');
        self::assertStringContainsString('Aucun doublon', $this->browser->followRedirect()->text());
        self::assertSame(0, $this->howMany(Track::class, ['id' => $singleId]));
        self::assertSame(1, $this->howMany(Listen::class, ['track' => $keptId]));
    }

    public function testRemembersTwoSongs(): void
    {
        $admin = $this->user(admin: true);
        $artist = $this->artist('Daft Punk');
        $this->track($admin, 'Get Lucky', $artist, duration: 249);
        $this->track($admin, 'Get Lucky', $artist, duration: 370);

        $this->browser->loginUser($admin);
        $page = $this->browser->request('GET', '/admin/content/duplicates');
        self::assertStringContainsString('Durées différentes', $page->text());
        $this->browser->submit($page->selectButton('Ce ne sont pas des doublons')->form());

        self::assertStringContainsString('Aucun doublon', $this->browser->followRedirect()->text());
        self::assertSame(2, $this->howMany(Track::class));
    }

    public function testRefusesWithoutTokenOrRights(): void
    {
        $user = $this->user();
        $a = $this->track($user);
        $b = $this->track($user);
        $form = ['keep' => $a->getId(), 'tracks' => [$a->getId(), $b->getId()]];

        foreach ([$user, $this->user('Admin', true)] as $account) {
            $this->browser->loginUser($account);
            $this->browser->request('POST', '/admin/content/duplicates/merge', $form);
            self::assertResponseStatusCodeSame(403);
        }

        self::assertSame(2, $this->howMany(Track::class));
    }

    // Two accounts: one with the duplicate only, the other with both everywhere.
    public function testLosesNothing(): void
    {
        [$one, $both] = [$this->user('Un'), $this->user('Deux')];
        $genre = $this->genre('Rock');
        $artist = $this->artist('Linkin Park');
        $album = $this->album($one, 'Faint', $artist);
        $duplicate = $this->track($one, 'Faint', $artist, $album, $genre)->setTrackNumber(7)->setCover('https://exemple.org/faint.jpg');
        $kept = $this->track($one, 'Faint', $artist);
        $other = $this->track($one, 'Numb', $artist);
        $live = $this->track($one, 'Faint', $artist, duration: 300);
        self::getContainer()->get(Duplicates::class)->dismiss([$duplicate, $live]);

        foreach ([[$one, $duplicate], [$both, $duplicate], [$both, $kept]] as [$user, $track]) {
            $this->save(new FavoriteTrack($user, $track));
            $this->save((new Listen())->setUser($user)->setTrack($track));
        }

        $alone = $this->playlist($one, 'Seul', $other, $duplicate);
        $twice = $this->playlist($both, 'Les deux', $duplicate, $other, $kept);
        $state = $this->save((new PlaybackState($one))->update([$other->getId(), $duplicate->getId()], [$duplicate->getId(), $other->getId()], 1, 42, true, 'all'));

        [$duplicateId, $keptId, $otherId, $liveId, $url] = [$duplicate->getId(), $kept->getId(), $other->getId(), $live->getId(), $duplicate->getSourceUrl()];
        self::getContainer()->get(TrackMerger::class)->merge($duplicate, $kept);
        $this->em()->clear();

        self::assertNull($this->em()->find(Track::class, $duplicateId));
        self::assertSame(3, $this->howMany(Listen::class, ['track' => $keptId]));
        self::assertSame(2, $this->howMany(FavoriteTrack::class));
        self::assertSame(2, $this->howMany(FavoriteTrack::class, ['track' => $keptId]));
        self::assertSame([$otherId => 1, $keptId => 2], $this->positions($alone->getId()));
        self::assertSame([$otherId => 2, $keptId => 3], $this->positions($twice->getId()));

        $state = $this->em()->find(PlaybackState::class, $state->getId());
        self::assertSame([[$otherId, $keptId], [$keptId, $otherId], 1, 42], [$state->getQueue(), $state->getSourceQueue(), $state->getCurrentIndex(), $state->getPosition()]);

        $kept = $this->em()->find(Track::class, $keptId);
        self::assertSame(['Faint', 7, 'https://exemple.org/faint.jpg', 'Rock'], [$kept->getAlbum()?->getTitle(), $kept->getTrackNumber(), $kept->getCover(), $kept->getGenres()->first()->getName()]);
        self::assertSame($keptId, $this->em()->getRepository(MergedSource::class)->findTrack($url)?->getId());

        // « Two songs » was said of the duplicate: true of the kept one.
        self::assertSame([], self::getContainer()->get(Duplicates::class)->groups());
        self::assertNotNull($this->em()->find(Track::class, $liveId));
    }

    public function testMergesAgainAndDropsTheEmptyAlbum(): void
    {
        $user = $this->user();
        $artist = $this->artist('Linkin Park');
        $first = $this->track($user, 'Faint', $artist);
        $second = $this->track($user, 'Faint', $artist, $this->album($user, 'Faint', $artist));
        $third = $this->track($user, 'Faint', $artist, $this->album($user, 'Meteora', $artist));
        $merger = self::getContainer()->get(TrackMerger::class);

        $merger->merge($first, $second);
        $merger->merge($second, $third);

        self::assertSame(2, $this->howMany(MergedSource::class, ['track' => $third]));
        self::assertSame(1, $this->howMany(Album::class));
        self::assertSame(1, $this->howMany(Track::class));
    }

    public function testAMergedVideoIsNotImportedAgain(): void
    {
        $user = $this->user();
        $kept = $this->track($user, 'Faint');
        $this->save(new MergedSource('https://www.youtube.com/watch?v=abcdefghijk', $kept));

        $this->expectException(TrackAlreadyImportedException::class);
        self::getContainer()->get(TrackImporter::class)->import('https://youtu.be/abcdefghijk', $user);
    }

    /** @return array<int, int> position by track */
    private function positions(int $playlist): array
    {
        $positions = [];

        foreach ($this->em()->getRepository(PlaylistTrack::class)->findBy(['playlist' => $playlist], ['position' => 'ASC']) as $entry) {
            $positions[$entry->getTrack()->getId()] = $entry->getPosition();
        }

        return $positions;
    }
}
