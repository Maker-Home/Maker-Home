<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * How a button of the kit looks (<x-button>, docs/codingStandards.md, Pages): one primary button to a
 * form, secondary for the rest, and danger only inside a confirm.
 */
enum ButtonVariant: string
{
    /** The one main act of a form or a head. */
    case Primary = 'primary';

    /** Any other act. */
    case Secondary = 'secondary';

    /** The act that confirms what cannot be undone, inside <x-confirm-action>. */
    case Danger = 'danger';

    /**
     * The kit's class of the colour a button of this variant is drawn in, beside `btn`.
     */
    public function colour(): string
    {
        return match ($this) {
            self::Primary => 'btn-primary',
            self::Secondary => 'btn-outline-primary',
            self::Danger => 'btn-danger',
        };
    }
}
