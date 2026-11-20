<?php

declare(strict_types=1);

namespace App\Support\Events;

/**
 * An event's picture read once from where it is kept, to be kept again as the picture of each event made
 * from it (docs/design.md EVT-15, EVT-38): a repeat, or an event started from it. Its bytes are held in a
 * file of the process's own with no name, with the width and height its record gave.
 */
final readonly class EventPictureCopy
{
    /**
     * @param  \SplFileObject  $bytes  The picture's bytes, read back from its start for each copy.
     * @param  int  $width  Its width in pixels.
     * @param  int  $height  Its height in pixels.
     */
    public function __construct(
        public \SplFileObject $bytes,
        public int $width,
        public int $height,
    ) {}
}
