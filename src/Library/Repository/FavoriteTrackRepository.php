<?php

namespace App\Library\Repository;

use App\Account\Entity\User;
use App\Library\Entity\FavoriteTrack;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<FavoriteTrack>
 */
class FavoriteTrackRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, FavoriteTrack::class);
    }

   public function findTrackIds(User $user): array
   {
       return $this->createQueryBuilder('f')
           ->select('IDENTITY(f.track)')
           ->andWhere('f.user = :user')
           ->setParameter('user', $user)
           ->orderBy('f.addedAt', 'DESC')
           ->getQuery()
           ->getSingleColumnResult()
       ;
   }

    /**
     * The figures of the favourites page: how many, how long, the last one added.
     *
     * @return array{count: int, seconds: int, lastAddedAt: ?\DateTimeImmutable}
     */
    public function summary(User $user): array
    {
        $row = $this->createQueryBuilder('f')
            ->select('COUNT(f.id) AS count', 'COALESCE(SUM(t.duration), 0) AS seconds', 'MAX(f.addedAt) AS lastAddedAt')
            ->innerJoin('f.track', 't')
            ->andWhere('f.user = :user')
            ->setParameter('user', $user)
            ->getQuery()
            ->getSingleResult()
        ;

        return [
            'count' => (int) $row['count'],
            'seconds' => (int) $row['seconds'],
            'lastAddedAt' => $row['lastAddedAt'] ? new \DateTimeImmutable($row['lastAddedAt']) : null,
        ];
    }
}
