<?php

namespace App\Library\EventListener;

use App\Library\Passing\PassingTracks;
use App\Library\Passing\WithPassingTracks;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\FinishRequestEvent;

final readonly class WithPassingTracksListener
{
    public function __construct(
        private PassingTracks $passingTracks,
    ) {}

    // Before the arguments of the controller are looked for: one may be a track.
    #[AsEventListener]
    public function onController(ControllerEvent $event): void
    {
        if ($event->isMainRequest() && $event->getAttributes(WithPassingTracks::class)) {
            $this->passingTracks->show();
        }
    }

    #[AsEventListener]
    public function onFinish(FinishRequestEvent $event): void
    {
        if ($event->isMainRequest()) {
            $this->passingTracks->hide();
        }
    }
}
