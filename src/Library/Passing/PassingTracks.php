<?php

namespace App\Library\Passing;

use Doctrine\ORM\EntityManagerInterface;

// Lifts the LibraryFilter, for the code that has to see the tracks passing through too.
final readonly class PassingTracks
{
    public function __construct(
        private EntityManagerInterface $em,
    ) {}

    /**
     * @template T
     *
     * @param callable(): T $callback
     *
     * @return T
     */
    public function including(callable $callback): mixed
    {
        // Already lifted: by the page, or by a caller.
        if (!$this->show()) {
            return $callback();
        }

        try {
            return $callback();
        } finally {
            $this->hide();
        }
    }

    // False when they were already visible.
    public function show(): bool
    {
        if (!$this->em->getFilters()->isEnabled(LibraryFilter::NAME)) {
            return false;
        }

        $this->em->getFilters()->suspend(LibraryFilter::NAME);

        return true;
    }

    public function hide(): void
    {
        if ($this->em->getFilters()->isSuspended(LibraryFilter::NAME)) {
            $this->em->getFilters()->restore(LibraryFilter::NAME);
        }
    }
}
