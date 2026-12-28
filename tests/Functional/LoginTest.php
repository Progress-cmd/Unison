<?php

namespace App\Tests\Functional;

use App\Tests\Support\AppTestCase;

final class LoginTest extends AppTestCase
{
    public function testLogsIn(): void
    {
        $this->logIn($this->user());

        self::assertResponseRedirects('/');
        $this->browser->followRedirect();
        self::assertResponseIsSuccessful();
        self::assertSelectorExists('#player');
    }

    public function testRefusesAWrongPassword(): void
    {
        $this->logIn($this->user(), 'autre-chose');

        self::assertResponseRedirects('/login');
        $this->browser->request('GET', '/');
        self::assertResponseRedirects('/login');
    }

    public function testRefusesADisabledAccount(): void
    {
        $user = $this->user();
        $user->disable();
        $this->em()->flush();

        $this->logIn($user);
        $this->browser->followRedirect();

        self::assertSelectorTextContains('body', 'Ce compte est désactivé.');
    }

    public function testPausesAfterFiveFailures(): void
    {
        $user = $this->user();
        for ($i = 0; $i < 5; ++$i) {
            $this->logIn($user, 'autre-chose');
        }

        $this->logIn($user);
        self::assertResponseRedirects('/login');
    }

    public function testNothingIsOpenToVisitors(): void
    {
        foreach (['/', '/library', '/history', '/tracks/1/stream', '/playback/state', '/admin'] as $url) {
            $this->browser->request('GET', $url);
            self::assertResponseRedirects('/login', message: $url);
        }
    }

    public function testTheAdministrationIsForAdmins(): void
    {
        $this->browser->loginUser($this->user());
        $this->browser->request('GET', '/admin');
        self::assertResponseStatusCodeSame(403);
    }
}
