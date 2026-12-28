<?php

namespace App\Library\Repository;

use App\Library\Entity\MergedSource;
use App\Library\Entity\Track;
use Doctrine\Bundle\DoctrineBundle\Repository\ServiceEntityRepository;
use Doctrine\Persistence\ManagerRegistry;

/**
 * @extends ServiceEntityRepository<MergedSource>
 */
class MergedSourceRepository extends ServiceEntityRepository
{
    public function __construct(ManagerRegistry $registry)
    {
        parent::__construct($registry, MergedSource::class);
    }

    public function findTrack(string $sourceUrl): ?Track
    {
        return $this->findOneBy(['sourceUrl' => $sourceUrl])?->getTrack();
    }

    /**
     * @param list<string> $urls
     *
     * @return list<string> those of a merged duplicate
     */
    public function findExistingSourceUrls(array $urls): array
    {
        return $urls ? array_map(fn (MergedSource $source) => $source->getSourceUrl(), $this->findBy(['sourceUrl' => $urls])) : [];
    }
}
