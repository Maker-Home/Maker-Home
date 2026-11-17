<?php

declare(strict_types=1);

namespace App\Enums\Access;

use App\Services\Access\CredentialResolvers;

/**
 * The types of thing a person shows a reader to be let in (docs/design.md ACC-4): each type is one
 * resolver in {@see CredentialResolvers}, which asks them in the order of these cases. The access card's
 * resolver is written and is not added yet, so no card is read at a reader. The record of each check
 * keeps the type of what was shown, never what was shown, and its read gives that type.
 */
enum AccessCredentialType: string
{
    /** A long random code bound to one person, which an admin makes and a scanner reads (ACC-4). */
    case PrintedCode = 'printedCode';

    /** The code a member's enrolled phone makes anew every few seconds and shows as a QR code (ACC-5). */
    case Badge = 'badge';

    /** The fixed code in the confirmation of a nonmember's registration, good at the places and in the times its class names (EVT-33, EVT-34). */
    case ClassPass = 'classPass';

    /** An access card's number, which a card reader reads (ACC-6). */
    case AccessCard = 'accessCard';
}
