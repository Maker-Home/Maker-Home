<?php

declare(strict_types=1);

namespace App\Support\HardwareReleases;

use App\Support\Files\FileRefused;
use App\Support\Refusal;

/**
 * A release's program the stored files would not keep (docs/design.md HW-15, SEC-17): thrown inside the
 * change that keeps it, so the release's record and its audit entries are undone together, and caught by
 * the part that keeps it, which answers the refusal. It never leaves the hardware part.
 */
final class ReleaseRefused extends \RuntimeException
{
    /**
     * @param  FileRefused|Refusal  $refusal  Why the program was not kept.
     */
    public function __construct(public readonly FileRefused|Refusal $refusal)
    {
        parent::__construct($refusal instanceof Refusal ? $refusal->devMessage : $refusal->reason->value);
    }
}
