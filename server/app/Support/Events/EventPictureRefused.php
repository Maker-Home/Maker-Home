<?php

declare(strict_types=1);

namespace App\Support\Events;

use App\Support\Files\FileRefused;
use App\Support\Refusal;

/**
 * An event's picture the stored files would not keep (docs/design.md EVT-38, SEC-17): thrown inside the
 * change that keeps it, so the picture's record and its audit entries, and an event or its repeats made in
 * the same change, are undone together, and caught by the part that keeps it, which answers the refusal. It
 * never leaves the events part.
 */
final class EventPictureRefused extends \RuntimeException
{
    /**
     * @param  FileRefused|Refusal  $refusal  Why the file was not kept.
     */
    public function __construct(public readonly FileRefused|Refusal $refusal)
    {
        parent::__construct($refusal instanceof Refusal ? $refusal->devMessage : $refusal->reason->value);
    }
}
