<?php

declare(strict_types=1);

namespace App\Enums\Checkouts;

/**
 * What a checkout does with the method the payer enters (docs/design.md PAY-9, PAY-25, PAY-46, D130):
 * nothing, so an invoice is paid through a plugin without saving a method; saved, for a payer who has
 * none; or saved in place of the saved one, in one step, as under a pay link's token or after a
 * reauthentication.
 */
enum CheckoutMethodSaving: string
{
    /** Not saved: the method pays this checkout and nothing later. */
    case None = 'none';

    /** Saved, for a payer who has no saved method. */
    case Save = 'save';

    /** Saved, and the saved one is ended with its removal ordered, in one step. */
    case Replace = 'replace';

    /**
     * Whether the method entered is saved.
     */
    public function saves(): bool
    {
        return $this !== self::None;
    }
}
