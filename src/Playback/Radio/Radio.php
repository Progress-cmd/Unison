<?php

namespace App\Playback\Radio;

use App\Account\Entity\User;
use App\Library\Entity\Track;
use App\Library\Repository\TrackRepository;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

// The radio of a track: tracks of the library that go with it, as many as asked for.
final class Radio
{
    // Seconds around a listen of the seed: the same sitting.
    private const SITTING = 1800;

    public function __construct(
        private readonly Connection $db,
        private readonly TrackRepository $trackRepository,
        private readonly RadioPicker $picker,
    ) {}

    /**
     * @param list<int> $seeds    the tracks to look like
     * @param list<int> $excluded already in the queue, in order
     *
     * @return list<Track>
     */
    public function tracks(User $user, array $seeds, array $excluded = [], int $count = 25): array
    {
        return $this->trackRepository->findByIdsInOrder(
            $this->picker->pick($this->library($user, $seeds), $seeds, $this->together($seeds), $excluded, $count),
        );
    }

    /**
     * @param list<int> $seeds
     *
     * @return array<int, Candidate>
     */
    private function library(User $user, array $seeds): array
    {
        $rows = $this->db->iterateAssociative(
            'SELECT t.id,
                    (SELECT GROUP_CONCAT(genre_id) FROM track_genre g WHERE g.track_id = t.id) genres,
                    (SELECT GROUP_CONCAT(artist_id) FROM track_artist a WHERE a.track_id = t.id) artists,
                    COALESCE(l.plays, 0) plays, l.last > :day heard, f.id IS NOT NULL favorite
               FROM track t
               LEFT JOIN favorite_track f ON f.track_id = t.id AND f.user_id = :user
               LEFT JOIN (SELECT track_id, COUNT(*) plays, MAX(listened_at) last FROM listens WHERE user_id = :user GROUP BY track_id) l ON l.track_id = t.id
              -- A radio can start from a track passing through.
              WHERE t.passing = 0 OR t.id IN (:seeds)',
            ['user' => $user->getId(), 'day' => (new \DateTimeImmutable('-12 hours', new \DateTimeZone('UTC')))->format('Y-m-d H:i:s'), 'seeds' => $seeds],
            ['seeds' => ArrayParameterType::INTEGER],
        );
        $library = [];
        $ids = fn (?string $list) => null === $list ? [] : array_map(intval(...), explode(',', $list));

        foreach ($rows as $row) {
            $library[(int) $row['id']] = new Candidate($ids($row['genres']), $ids($row['artists']), (int) $row['plays'], (bool) $row['favorite'], (bool) $row['heard']);
        }

        return $library;
    }

    /**
     * What was listened to around the seeds, by anyone: everybody's ear knows what goes together.
     *
     * @param list<int> $seeds
     *
     * @return array<int, int> times, by track
     */
    private function together(array $seeds): array
    {
        return array_map(intval(...), $this->db->fetchAllKeyValue(
            'SELECT o.track_id, COUNT(DISTINCT s.id)
               FROM listens s
               JOIN listens o ON o.user_id = s.user_id
                AND o.listened_at BETWEEN s.listened_at - INTERVAL '.self::SITTING.' SECOND AND s.listened_at + INTERVAL '.self::SITTING.' SECOND
              WHERE s.track_id IN (?) AND o.track_id NOT IN (?)
              GROUP BY o.track_id',
            [$seeds, $seeds],
            [ArrayParameterType::INTEGER, ArrayParameterType::INTEGER],
        ));
    }
}
