<?php

namespace App\Library\Passing;

use App\Library\Entity\Artist;
use App\Library\Entity\Genre;
use App\Library\Entity\Track;
use Doctrine\ORM\Mapping\ClassMetadata;
use Doctrine\ORM\Query\Filter\SQLFilter;

// The tracks passing through (Track::$passing: the radio's discoveries) aren't in the library: this
// filter, always on, keeps them out of every Doctrine query, with the artists and genres only they
// have. The few places that need them ask for it (PassingTracks, WithPassingTracks). Queries written
// in SQL aren't filtered: they say « passing = 0 » themselves.
final class LibraryFilter extends SQLFilter
{
    public const NAME = 'library';

    public function addFilterConstraint(ClassMetadata $targetEntity, string $targetTableAlias): string
    {
        return match ($targetEntity->getName()) {
            Track::class => $targetTableAlias.'.passing = 0',
            Artist::class => self::artist($targetTableAlias),
            Genre::class => self::only('track_genre', 'genre_id', $targetTableAlias),
            default => '',
        };
    }

    public static function artist(string $alias): string
    {
        return self::only('track_artist', 'artist_id', $alias, " OR EXISTS (SELECT 1 FROM album_artist pa WHERE pa.artist_id = $alias.id)");
    }

    // Out when all it has is passing through. With nothing at all, it stays, as before.
    private static function only(string $table, string $column, string $alias, string $or = ''): string
    {
        $has = fn (int $passing) => "EXISTS (SELECT 1 FROM $table pl JOIN track pt ON pt.id = pl.track_id WHERE pl.$column = $alias.id AND pt.passing = $passing)";

        return "(NOT {$has(1)} OR {$has(0)}$or)";
    }
}
