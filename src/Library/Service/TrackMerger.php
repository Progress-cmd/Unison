<?php

namespace App\Library\Service;

use App\Library\Entity\Track;
use Doctrine\DBAL\Connection;
use Doctrine\ORM\EntityManagerInterface;

// Makes one track of two: everything attached to the duplicate goes to the one kept, for every
// account, then the duplicate is removed with its file.
final readonly class TrackMerger
{
    public function __construct(
        private EntityManagerInterface $em,
        private ContentRemover $contentRemover,
    ) {}

    public function merge(Track $duplicate, Track $kept): void
    {
        if ($duplicate === $kept) {
            throw new \InvalidArgumentException('A track cannot be merged into itself.');
        }

        $album = $duplicate->getAlbum();

        // All or nothing; the file only goes once the rest is saved.
        $this->em->wrapInTransaction(function () use ($duplicate, $kept): void {
            $this->complete($kept, $duplicate);
            $this->em->flush();

            $connection = $this->em->getConnection();
            $this->move($connection, $duplicate->getId(), $kept->getId());
            // Remembered for the next imports (MergedSource).
            $connection->insert('merged_source', ['source_url' => $duplicate->getSourceUrl(), 'track_id' => $kept->getId()]);
        });

        $this->contentRemover->removeTrack($duplicate);

        // A single imported as an album of one title: nothing left in it.
        if (null !== $album && 0 === $this->em->getRepository(Track::class)->count(['album' => $album])) {
            $this->em->refresh($album);
            $this->contentRemover->removeAlbum($album);
        }
    }

    // What the duplicate knows and the kept one doesn't.
    private function complete(Track $kept, Track $duplicate): void
    {
        if (null === $kept->getAlbum() && null !== $duplicate->getAlbum()) {
            $kept->setAlbum($duplicate->getAlbum());
            $kept->setSourceAlbum($kept->getSourceAlbum() ?? $duplicate->getSourceAlbum());
            $kept->setTrackNumber($duplicate->getTrackNumber());
        }

        if (null === $kept->getCover()) {
            $kept->setCover($duplicate->getCover());
        }

        if ($kept->getGenres()->isEmpty()) {
            foreach ($duplicate->getGenres() as $genre) {
                $kept->addGenre($genre);
            }
        }
    }

    // What an account took out of a « 100 % » (MixExclusion) doesn't follow: with the song there
    // twice, one was perhaps removed to keep the other.
    private function move(Connection $connection, int $from, int $to): void
    {
        $ids = ['from' => $from, 'to' => $to];

        $connection->executeStatement('UPDATE listens SET track_id = :to WHERE track_id = :from', $ids);

        // IGNORE: where both were, the kept one stays at its place, and the other goes with its track.
        $connection->executeStatement('UPDATE IGNORE favorite_track SET track_id = :to WHERE track_id = :from', $ids);
        $connection->executeStatement('UPDATE IGNORE playlist_track SET track_id = :to WHERE track_id = :from', $ids);

        // Merged into the duplicate before, so now into the kept one.
        $connection->executeStatement('UPDATE merged_source SET track_id = :to WHERE track_id = :from', $ids);

        // Another version of the duplicate is another version of the kept one.
        $connection->executeStatement('INSERT IGNORE INTO distinct_tracks (first_id, second_id)
            SELECT LEAST(other, :to), GREATEST(other, :to)
            FROM (SELECT IF(first_id = :from, second_id, first_id) other FROM distinct_tracks WHERE :from IN (first_id, second_id)) pairs
            WHERE other <> :to', $ids);

        $connection->executeStatement('UPDATE playback_state SET radio = :to WHERE radio = :from', $ids);
        $this->moveQueues($connection, $from, $to);
    }

    // The saved queues are lists of ids.
    private function moveQueues(Connection $connection, int $from, int $to): void
    {
        foreach ($connection->fetchAllAssociative('SELECT id, queue, source_queue FROM playback_state') as $state) {
            $queues = array_map(fn (string $json) => json_decode($json, true, flags: JSON_THROW_ON_ERROR), [$state['queue'], $state['source_queue']]);

            if (!in_array($from, array_merge(...$queues), true)) {
                continue;
            }

            [$queue, $source] = array_map(fn (array $ids) => json_encode(array_map(fn ($id) => $id === $from ? $to : $id, $ids)), $queues);
            $connection->update('playback_state', ['queue' => $queue, 'source_queue' => $source], ['id' => $state['id']]);
        }
    }
}
