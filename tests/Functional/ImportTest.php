<?php

namespace App\Tests\Functional;

use App\Import\Message\ImportPlaylist;
use App\Import\Message\ImportTrack;
use App\Tests\Support\AppTestCase;

final class ImportTest extends AppTestCase
{
    public function testSendsTheLinksToTheWorker(): void
    {
        $this->send("https://www.youtube.com/watch?v=abc\nhttps://www.youtube.com/playlist?list=def");

        self::assertResponseRedirects('/import');
        self::assertSame([ImportTrack::class, ImportPlaylist::class], $this->sent());
    }

    public function testRefusesALinkFromElsewhere(): void
    {
        $this->send('https://exemple.fr/musique.mp3');

        self::assertResponseStatusCodeSame(422);
        self::assertSame([], $this->sent());
    }

    private function send(string $links): void
    {
        $this->browser->loginUser($this->user());
        $form = $this->browser->request('GET', '/import')->filter('form[name=import]')->form(['import[urls]' => $links]);
        $this->browser->submit($form);
    }

    /** @return list<class-string> */
    private function sent(): array
    {
        return array_map(fn ($envelope) => $envelope->getMessage()::class, self::getContainer()->get('messenger.transport.async')->getSent());
    }
}
