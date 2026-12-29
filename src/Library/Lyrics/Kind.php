<?php

namespace App\Library\Lyrics;

enum Kind: string
{
    // Each line with its time.
    case Synced = 'synced';
    case Text = 'text';
    // Nothing is sung.
    case Instrumental = 'instrumental';
    case None = 'none';
}
