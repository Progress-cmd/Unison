<?php

namespace App\Library\Passing;

// On a controller: the whole page sees the tracks passing through, from the {id} of its address
// to its template. For what plays them, and what remembers them.
#[\Attribute(\Attribute::TARGET_CLASS | \Attribute::TARGET_METHOD)]
final class WithPassingTracks
{
}
