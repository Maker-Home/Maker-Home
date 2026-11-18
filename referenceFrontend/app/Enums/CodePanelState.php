<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * How the code panel stands (<x-code-panel>), the code an instructor shows to let a person in at the
 * door: open with the code shown, a person paying, the seat used, or the code ended unused. Each is
 * drawn with its own icon, and a screen reader hears its word before the line, so the colour is never
 * the only sign.
 */
enum CodePanelState: string
{
    /** The code is shown, with what the person does with it. */
    case Open = 'open';

    /** A person scanned the code and is paying for the seat. */
    case Paying = 'paying';

    /** The seat is paid: the person is on the roster. */
    case Used = 'used';

    /** The code ran out and nobody used it. */
    case Ended = 'ended';

    /**
     * The icon drawn before the state's line, from resources/icons. While the code is open the code
     * itself is the sign and the line is for a screen reader alone, so it draws none.
     */
    public function icon(): ?string
    {
        return match ($this) {
            self::Open => null,
            self::Paying => 'hourglass',
            self::Used => 'circle-check',
            self::Ended => 'hourglass-off',
        };
    }

    /**
     * The word a screen reader hears before the state's line, in place of the colour and the icon.
     */
    public function word(): string
    {
        return match ($this) {
            self::Open => 'Open',
            self::Paying => 'Paying',
            self::Used => 'Used',
            self::Ended => 'Ended',
        };
    }
}
