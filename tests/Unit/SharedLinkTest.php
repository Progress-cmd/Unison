<?php

namespace App\Tests\Unit;

use App\Import\Service\SharedLink;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;

final class SharedLinkTest extends TestCase
{
    private const VIDEO = 'https://www.youtube.com/watch?v=dQw4w9WgXcQ';

    #[TestWith(['https://youtu.be/dQw4w9WgXcQ?si=abc', self::VIDEO])]
    #[TestWith(['Regarde « Titre » https://www.youtube.com/watch?feature=share&v=dQw4w9WgXcQ sur YouTube', self::VIDEO])]
    #[TestWith(['https://music.youtube.com/watch?v=dQw4w9WgXcQ&list=RDAMVM', self::VIDEO])]
    #[TestWith(['https://m.youtube.com/watch?v=dQw4w9WgXcQ', self::VIDEO])]
    #[TestWith(['https://youtube.com/shorts/dQw4w9WgXcQ?si=abc', self::VIDEO])]
    #[TestWith(['https://music.youtube.com/playlist?list=OLAK5uy_abc-1&si=x', 'https://www.youtube.com/playlist?list=OLAK5uy_abc-1'])]
    #[TestWith(['https://www.youtube.com/@artiste', null])]
    #[TestWith(['https://www.youtube.com/watch?v[]=dQw4w9WgXcQ', null])]
    #[TestWith(['https://youtube.com.exemple.fr/watch?v=dQw4w9WgXcQ', null])]
    #[TestWith(['Daft Punk Get Lucky', null])]
    public function testFindsTheVideoOrThePlaylist(string $text, ?string $url): void
    {
        self::assertSame($url, SharedLink::find($text)['url'] ?? null);
    }
}
