<?php

declare(strict_types=1);

namespace App\Enums\Imports;

/**
 * Why a link from a source's record ended (MIG-2, MIG-3). An ended link leads nowhere: its record matches
 * nobody and places nothing through it.
 */
enum ImportLinkEnd: string
{
    /** An admin undid a link made by mistake; the record waits to be linked again by hand. */
    case Undone = 'undone';

    /** A member's link to a household's membership, ended when they left the household. */
    case LeftHousehold = 'leftHousehold';

    /** A membership record's link, ended by the run that ended its membership because its person moved to another plan at the source. */
    case MovedPlan = 'movedPlan';

    /** A membership record's link, ended by the run that ended its membership because the source switched the record off, so it is not in force there. */
    case NotInForce = 'notInForce';

    /** A record the source stopped giving: the run ended what it placed, or kept it as history. */
    case Gone = 'gone';
}
