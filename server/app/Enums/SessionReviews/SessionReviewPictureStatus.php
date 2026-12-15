<?php

declare(strict_types=1);

namespace App\Enums\SessionReviews;

/**
 * Which session reviews the list keeps by their pictures (docs/design.md EVT-47): those with a picture waiting
 * for an admin's approval, or those with a picture approved for the program's page.
 */
enum SessionReviewPictureStatus: string
{
    /** It has a picture not yet approved. */
    case Waiting = 'waiting';

    /** It has a picture approved for the program's page. */
    case Approved = 'approved';
}
