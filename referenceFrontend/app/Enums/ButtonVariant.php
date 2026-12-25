<?php

declare(strict_types=1);

namespace App\Enums;

/**
 * How a button of the kit looks (<x-button>, `docs/reference/frontend.md`, The kit's components): one primary button to a
 * form, secondary for the rest, danger only inside a confirm, link inside a sentence or a row, and soft on
 * the list bar.
 */
enum ButtonVariant: string
{
    /** The one main act of a form or a head. */
    case Primary = 'primary';

    /** Any other act. */
    case Secondary = 'secondary';

    /** The act that confirms what cannot be undone, inside <x-confirm-action>. */
    case Danger = 'danger';

    /** An act of text weight inside a sentence or a row, where a drawn button would be too heavy. */
    case Link = 'link';

    /** A button of the list bar and its pills. */
    case Soft = 'soft';

    /**
     * The kit's class of the colour a button of this variant is drawn in, beside `btn`.
     */
    public function colour(): string
    {
        return match ($this) {
            self::Primary => 'btn-primary',
            self::Secondary => 'btn-outline-primary',
            self::Danger => 'btn-danger',
            self::Link => 'btn-link',
            self::Soft => 'mh-btn--soft',
        };
    }
}
