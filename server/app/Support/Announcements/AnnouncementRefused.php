<?php

declare(strict_types=1);

namespace App\Support\Announcements;

use App\Support\Refusal;

/**
 * Thrown inside the transaction that posts an announcement when any step of it is refused, so the
 * announcement, its list and its broadcast made before it are rolled back, and caught outside it to answer the
 * refusal (docs/design.md MSG-12, MSG-4).
 */
final class AnnouncementRefused extends \RuntimeException
{
    /**
     * @param  Refusal  $refusal  The refusal to answer.
     */
    public function __construct(public readonly Refusal $refusal)
    {
        parent::__construct($refusal->devMessage);
    }
}
