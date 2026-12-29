<?php

namespace App\Playback\Outside;

use App\Account\Entity\User;
use App\Library\Entity\Track;
use App\Shared\Stats\LocalCalendar;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\ORM\EntityManagerInterface;
use Random\Randomizer;

// The tracks from outside the library that the radio slips among ours: which are ready to be played,
// what each account made of them, and which stay.
//
// They pass through (Track::$passing). Listened to in full on two different days, by anyone, they
// join the library; put in the favourites or in a playlist too (KeepPassingTrackListener). The
// others lose their file after a while (OutsideCleaner), not what is noted here.
final class OutsideTracks
{
    // How many are ready ahead: at one in three, more than half an hour of radio.
    public const STOCK = 4;
    public const FILE_DAYS = 30;
    // Two of ours, then one from outside.
    public const ONE_IN = 3;
    private const DAYS_TO_KEEP = 2;
    // One in that many, among those of a radio, was already listened to in full: it comes back, and
    // that is how it can stay.
    private const AGAIN = 4;

    public function __construct(
        private readonly EntityManagerInterface $em,
        private readonly Randomizer $random = new Randomizer(),
    ) {}

    /**
     * What this account's radio could play now: with their file, not skipped by it, nor heard in the
     * last 12 hours.
     *
     * @param list<int> $seeds
     * @param list<int> $queued
     *
     * @return array{new: list<int>, again: list<int>} those it never heard to the end, those it did
     */
    public function ready(User $user, array $seeds, array $queued): array
    {
        $rows = $seeds ? $this->em->getConnection()->fetchAllKeyValue(
            'SELECT t.id, EXISTS (SELECT 1 FROM outside_hearing h WHERE h.track_id = t.id AND h.user_id = :user) heard
               FROM outside_suggestion s
               JOIN track t ON t.id = s.track_id
              WHERE s.seed_id IN (:seeds) AND t.passing = 1 AND t.file_until > :now AND t.id NOT IN (:queued)
                AND NOT EXISTS (SELECT 1 FROM outside_hearing h WHERE h.track_id = t.id AND h.user_id = :user AND h.in_full = 0)
                AND NOT EXISTS (SELECT 1 FROM listens l WHERE l.track_id = t.id AND l.user_id = :user AND l.listened_at > :recent)
              GROUP BY t.id ORDER BY MIN(s.id)',
            [
                'user' => $user->getId(),
                'seeds' => $seeds,
                'queued' => $queued ?: [0],
                'now' => $this->utc('now'),
                'recent' => $this->utc('-12 hours'),
            ],
            ['seeds' => ArrayParameterType::INTEGER, 'queued' => ArrayParameterType::INTEGER],
        ) : [];

        return ['new' => array_keys(array_filter($rows, fn ($heard) => !$heard)), 'again' => array_keys(array_filter($rows))];
    }

    /**
     * @param list<int> $seeds
     * @param list<int> $queued
     *
     * @return list<int>
     */
    public function pick(User $user, array $seeds, array $queued, int $count): array
    {
        ['new' => $new, 'again' => $again] = $this->ready($user, $seeds, $queued);
        $again = $this->random->shuffleArray($again);
        $picked = [];

        while (count($picked) < $count && ($new || $again)) {
            $picked[] = $again && (!$new || 1 === $this->random->getInt(1, self::AGAIN)) ? array_shift($again) : array_shift($new);
        }

        return $picked;
    }

    /**
     * Notes that the account listened to the track in full, or skipped it. $at: when, if not now (an
     * app that was offline).
     *
     * @return bool whether it has just joined the library
     */
    public function heard(User $user, Track $track, bool $inFull, \DateTimeImmutable $at = new \DateTimeImmutable()): bool
    {
        if (!$track->isPassing()) {
            return false;
        }

        // Listened to in full, then skipped the same day: it was liked all the same.
        $this->em->getConnection()->executeStatement(
            'INSERT INTO outside_hearing (track_id, user_id, heard_on, in_full) VALUES (?, ?, ?, ?)
                ON DUPLICATE KEY UPDATE in_full = GREATEST(in_full, VALUES(in_full))',
            [$track->getId(), $user->getId(), $at->setTimezone(new \DateTimeZone(LocalCalendar::TIMEZONE))->format('Y-m-d'), (int) $inFull],
        );

        if (!$inFull) {
            return false;
        }

        $days = $this->em->getConnection()->fetchOne('SELECT COUNT(DISTINCT heard_on) FROM outside_hearing WHERE track_id = ? AND in_full = 1', [$track->getId()]);

        if ($days >= self::DAYS_TO_KEEP) {
            $track->keep($user);
        } elseif (null !== $track->getFileUntil()) {
            // Time to come back.
            $track->passThrough(self::fileUntil());
        }

        $this->em->flush();

        return !$track->isPassing();
    }

    /**
     * @param list<Track> $ours
     * @param list<Track> $outside
     *
     * @return list<Track>
     */
    public static function mix(array $ours, array $outside): array
    {
        $mixed = [];

        while ($ours || $outside) {
            array_push($mixed, ...array_splice($ours, 0, self::ONE_IN - 1), ...array_splice($outside, 0, 1));
        }

        return $mixed;
    }

    public static function fileUntil(): \DateTimeImmutable
    {
        return new \DateTimeImmutable('+'.self::FILE_DAYS.' days');
    }

    private function utc(string $when): string
    {
        return (new \DateTimeImmutable($when, new \DateTimeZone('UTC')))->format('Y-m-d H:i:s');
    }
}
