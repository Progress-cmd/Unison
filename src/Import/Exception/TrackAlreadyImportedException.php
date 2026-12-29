<?php

namespace App\Import\Exception;

use App\Library\Entity\Track;

final class TrackAlreadyImportedException extends \RuntimeException
{
    public function __construct(public readonly string $trackTitle, public readonly Track $track)
    {
        parent::__construct('Ce morceau est déjà dans la bibliothèque : '.$trackTitle);
    }
}
