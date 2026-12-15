<?php

declare(strict_types=1);

namespace App\Support\SessionReviews;

use App\Support\Files\FileRefused;
use App\Support\Refusal;

/**
 * A session review's picture the stored files would not keep (docs/design.md EVT-47, SEC-17): thrown inside the
 * change that adds it, so the picture's record and its audit entries are undone together, and caught by the
 * part that adds pictures, which answers the refusal. It never leaves that part.
 */
final class SessionReviewPictureRefused extends \RuntimeException
{
    /**
     * @param  FileRefused|Refusal  $refusal  Why the file was not kept.
     */
    public function __construct(public readonly FileRefused|Refusal $refusal)
    {
        parent::__construct($refusal instanceof Refusal ? $refusal->devMessage : $refusal->reason->value);
    }
}
