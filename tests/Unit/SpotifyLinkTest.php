<?php

namespace App\Tests\Unit;

use App\Import\Spotify\SpotifyLink;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SpotifyLinkTest extends TestCase
{
    private const CODE = '37i9dQZF1DX4UtSsGT1Sbe';

    #[DataProvider('links')]
    public function testFindsTheLink(string $text, ?string $kind): void
    {
        self::assertSame($kind ? ['kind' => $kind, 'code' => self::CODE] : null, SpotifyLink::find($text));
    }

    public static function links(): iterable
    {
        yield 'copied' => ['https://open.spotify.com/playlist/'.self::CODE.'?si=abc123', 'playlist'];
        yield 'with a language' => ['https://open.spotify.com/intl-fr/track/'.self::CODE, 'track'];
        yield 'inside a sentence' => ['Écoute ça : https://open.spotify.com/album/'.self::CODE.' !', 'album'];
        yield 'address of the application' => ['spotify:playlist:'.self::CODE, 'playlist'];
        yield 'an artist' => ['https://open.spotify.com/artist/'.self::CODE, null];
        yield 'too long' => ['https://open.spotify.com/playlist/'.self::CODE.'x', null];
        yield 'a search' => ['spotify playlist', null];
        yield 'YouTube' => ['https://www.youtube.com/playlist?list=PL1234567890', null];
    }
}
