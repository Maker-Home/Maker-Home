<?php

declare(strict_types=1);

namespace App\Enums\Imports;

/**
 * Why a link from a source's record ended (docs/design.md MIG-3, R208, R251, R253, and the ruling on who is a member). An ended link leads
 * nowhere: its record matches nobody and places nothing through it.
 */
enum ImportLinkEnd: string
{
    /** An admin undid a link made by mistake; the record waits to be linked again by hand. */
    case Undone = 'undone';

    /** A member's link to a household's membership, ended when they left the household. */
    case LeftHousehold = 'leftHousehold';

    /** An admin settled a record the source no longer gives. */
    case Settled = 'settled';

    /** A membership record's link, ended by the run that ended its membership because its person moved to another plan at the source. */
    case MovedPlan = 'movedPlan';

    /** A membership record's link, ended by the run that ended its membership because the source switched the record off: it is in force there no longer. */
    case NotInForce = 'notInForce';
}
