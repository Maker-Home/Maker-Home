<?php

declare(strict_types=1);

namespace App\Enums\ShadowBilling;

/**
 * How what this system would have charged differs from what the import source charged (docs/design.md
 * MIG-15, MIG-40). A charge that agrees has none.
 */
enum ShadowChargeDifference: string
{
    /** The amount before tax differs. */
    case Amount = 'amount';

    /** The tax differs. */
    case Tax = 'tax';

    /** The source raised its invoice on another day than the term fell due here. */
    case Day = 'day';

    /** The source raised no renewal invoice for it, as a whole import run after the day shows. */
    case NotCharged = 'notCharged';

    /** The source raised a renewal invoice that this system did not expect. */
    case NotExpected = 'notExpected';
}
