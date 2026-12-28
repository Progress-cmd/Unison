<?php

namespace App\Tests\Functional;

use App\Tests\Support\AppTestCase;

final class SearchTest extends AppTestCase
{
    public function testFindsATrackDespiteAMistake(): void
    {
        $user = $this->user(admin: true);
        $artist = $this->artist('Linkin Park');
        $this->track($user, 'Numb', $artist, $this->album($user, 'Meteora', $artist));
        $this->track($user, 'Titre sans rapport');
        $this->browser->loginUser($user);

        $page = $this->browser->request('GET', '/import?q=linkin+prak');
        self::assertSelectorTextContains('.search-approximate', "Rien d'exact pour « linkin prak »");
        self::assertSame(['Numb'], $page->filter('.search-results li.track .track-title')->each(fn ($title) => trim($title->text())));

        $this->browser->request('GET', '/import?q=linkin+park');
        self::assertSelectorNotExists('.search-approximate');
        self::assertSelectorTextContains('.search-results', 'Numb');

        // The administration: the track, its album and its artist.
        $this->browser->request('GET', '/admin/content?q=linkin+prak');
        self::assertSelectorTextContains('main', 'Numb');
        self::assertSelectorTextContains('main', 'Meteora');
        self::assertSelectorTextNotContains('main', 'Titre sans rapport');
    }
}
