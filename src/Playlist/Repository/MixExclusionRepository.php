<?php

namespace App\Playlist\Repository;

use App\Account\Entity\User;
use App\Library\Entity\Track;
use App\Playlist\Entity\MixExclusion;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<MixExclusion>
 */
class MixExclusionRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MixExclusion::class);
    }

    public function isHidden(User $user, string $kind, int $refId): bool
    {
        return null !== $this->findOneBy(['user' => $user, 'kind' => $kind, 'refId' => $refId, 'track' => null]);
    }

    public function setHidden(User $user, string $kind, int $refId, bool $hidden): void
    {
        $existing = $this->findOneBy(['user' => $user, 'kind' => $kind, 'refId' => $refId, 'track' => null]);

        if ($hidden && null === $existing) {
            $this->getEntityManager()->persist(new MixExclusion($user, $kind, $refId));
        } elseif (!$hidden && null !== $existing) {
            $this->getEntityManager()->remove($existing);
        }

        $this->getEntityManager()->flush();
    }

    /**
     * The tracks taken out of this playlist, the last removed first.
     *
     * @return list<Track>
     */
    public function removedTracks(User $user, string $kind, int $refId): array
    {
        $exclusions = $this->createQueryBuilder('e')
            ->innerJoin('e.track', 't')
            ->addSelect('t')
            ->andWhere('e.user = :user AND e.kind = :kind AND e.refId = :ref')
            ->setParameter('user', $user)
            ->setParameter('kind', $kind)
            ->setParameter('ref', $refId)
            ->orderBy('e.createdAt', 'DESC')
            ->getQuery()
            ->getResult()
        ;

        return array_map(fn (MixExclusion $exclusion) => $exclusion->getTrack(), $exclusions);
    }

    public function removeTrack(User $user, string $kind, int $refId, Track $track): void
    {
        if (null === $this->findOneBy(['user' => $user, 'kind' => $kind, 'refId' => $refId, 'track' => $track])) {
            $this->getEntityManager()->persist(new MixExclusion($user, $kind, $refId, $track));
            $this->getEntityManager()->flush();
        }
    }

    // Puts back one track, or all of them without $track.
    public function restoreTracks(User $user, string $kind, int $refId, ?Track $track = null): void
    {
        $qb = $this->createQueryBuilder('e')
            ->delete()
            ->andWhere('e.user = :user AND e.kind = :kind AND e.refId = :ref')
            ->setParameter('user', $user)
            ->setParameter('kind', $kind)
            ->setParameter('ref', $refId)
        ;

        null === $track
            ? $qb->andWhere('e.track IS NOT NULL')
            : $qb->andWhere('e.track = :track')->setParameter('track', $track);

        $qb->getQuery()->execute();
    }
}
