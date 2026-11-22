<?php

declare(strict_types=1);

namespace App\Enums\Announcements;

/**
 * How much of an announcement the text of a persistent place holds (docs/design.md MSG-12).
 */
enum PersistentPlaceFit: string
{
    /** All of its title and body. */
    case Whole = 'whole';

    /** The start of it, ended with an ellipsis, as much as there is room for. */
    case Cut = 'cut';

    /** None of it: there is no room. */
    case LeftOut = 'leftOut';
}
