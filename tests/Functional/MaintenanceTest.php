<?php

namespace App\Tests\Functional;

use App\Playback\Outside\OutsideTracks;
use App\Tests\Support\AppTestCase;

final class MaintenanceTest extends AppTestCase
{
    // The files of the discoveries, counted apart, with their size.
    public function testShowsTheDiscoveriesPassingThrough(): void
    {
        $admin = $this->user(admin: true);
        $this->save($this->track($admin)->passThrough(OutsideTracks::fileUntil()));
        $this->browser->loginUser($admin);

        $this->browser->request('GET', '/admin/maintenance/files');

        self::assertResponseIsSuccessful();
        self::assertStringContainsString('1 découverte de la radio est de passage (0 o)', $this->browser->getResponse()->getContent());
    }
}
