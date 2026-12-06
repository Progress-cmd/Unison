<?php

namespace App\History\Recap;

use App\Account\Entity\User;
use Symfony\Bundle\SecurityBundle\Security;
use Twig\Attribute\AsTwigFunction;

// Where the year recap is announced: a banner on the home page (December and January), and the
// list of years on « Mes écoutes ».
final class RecapExtension
{
    public function __construct(
        private readonly YearRecap $yearRecap,
        private readonly Security $security,
    ) {}

    #[AsTwigFunction('recap_announced_year')]
    public function announcedYear(): ?int
    {
        $user = $this->security->getUser();

        return $user instanceof User ? $this->yearRecap->announcedYear($user) : null;
    }

    /**
     * @return list<int> the years whose recap can be opened, newest first
     */
    #[AsTwigFunction('recap_years')]
    public function years(): array
    {
        $user = $this->security->getUser();

        if (!$user instanceof User) {
            return [];
        }

        return array_values(array_filter($this->yearRecap->yearsWithListens($user), $this->yearRecap->isOpen(...)));
    }
}
