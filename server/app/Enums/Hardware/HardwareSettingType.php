<?php

declare(strict_types=1);

namespace App\Enums\Hardware;

/**
 * The type of a setting a type of hardware states for its pieces (docs/design.md HW-17).
 */
enum HardwareSettingType: string
{
    /** A whole number, inside one of the setting's ranges. */
    case Integer = 'integer';

    /** One of the setting's choices, as text. */
    case Choice = 'choice';

    /** A line of text, of the setting's pattern and at most its length. */
    case Text = 'text';

    /** A moment, in ISO 8601 with its offset, answered in UTC. */
    case Moment = 'moment';
}
