<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Payments;

use App\Support\Admin\IdempotencyKeys;
use Illuminate\Http\Request;

/**
 * What the forms of the Payments page share: the key each sends once (API-4). A form carries the key
 * the page drew for it, so a press sent twice, or sent again after the dialog that confirms it is you, is
 * one act at the API.
 */
final class PaymentForms
{
    /** The back link's words on a checkout begun from the Payments page. */
    public const string BACK_LABEL = 'Back to Payments';

    /**
     * The key the form sent, where it is one of the forms' own, and otherwise a fresh one.
     *
     * @param  Request  $request  The form.
     * @param  IdempotencyKeys  $keys  A fresh key.
     */
    public static function keyOf(Request $request, IdempotencyKeys $keys): string
    {
        $sent = $request->request->get(IdempotencyKeys::FIELD);

        return is_string($sent) && preg_match('/^[0-9a-f]{32}$/', $sent) === 1 ? $sent : $keys->forForm($request, null);
    }
}
