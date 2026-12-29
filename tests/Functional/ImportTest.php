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

    // Shared from the YouTube app: shown, and imported only once asked.
    public function testAsksBeforeImportingWhatIsShared(): void
    {
        $this->browser->loginUser($this->user());
        $page = $this->browser->request('GET', '/import?share_text='.urlencode('Écoute ça https://youtu.be/dQw4w9WgXcQ?si=suivi'));

        self::assertSame([], $this->sent());
        $this->browser->submit($page->filter('.import-shared form')->form());
        self::assertResponseIsSuccessful();
        self::assertSame([ImportTrack::class], $this->sent());
    }

    public function testRecognizesWhatIsSharedAndAlreadyHere(): void
    {
        $user = $this->user();
        $track = $this->track($user, 'Déjà là')->setSourceUrl('https://www.youtube.com/watch?v=dQw4w9WgXcQ');
        $this->save($track);
        $this->browser->loginUser($user);

        // In the search too.
        foreach (['share_url', 'q'] as $field) {
            $page = $this->browser->request('GET', '/import?'.http_build_query([$field => 'https://music.youtube.com/watch?v=dQw4w9WgXcQ&list=RDAMVM']));
            self::assertSame('Déjà là', $page->filter('.import-shared .track-title')->text());
            self::assertCount(0, $page->filter('.import-shared .youtube-import'));
        }
    }

    public function testSaysWhenAShareHasNoLink(): void
    {
        $this->browser->loginUser($this->user());
        $this->browser->request('GET', '/import?share_text='.urlencode('https://exemple.fr/musique'));

        self::assertSelectorTextContains('.import-main [role=alert]', 'ne contient pas de lien');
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
