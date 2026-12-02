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

    /**
     * A text a piece needs that no person reads back, such as a camera's password: kept encrypted, answered
     * as itself only to the piece's own key on its own read, and to everyone else as true where it is set.
     */
    case Secret = 'secret';

    /** The id of another piece of hardware, one that holds a latch: a type whose own permissions hold the access check. */
    case Hardware = 'hardware';

    /** Whether a value of this type is kept encrypted and never answered to a person. */
    public function isSecret(): bool
    {
        return $this === self::Secret;
    }
}
