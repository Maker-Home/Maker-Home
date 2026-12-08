<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Payments;

use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Request;

/**
 * What the forms of the Billing page share: the key each sends once (API-4). A form carries the key
 * the page drew for it, so a press sent twice, or sent again after the dialog that confirms it is you, is
 * one act at the API. A form that pays an invoice from the invoice's own page carries that back
 * ({@see self::FROM_INVOICE}), and leads back there.
 */
final class PaymentForms
{
    /** The back link's words on a checkout begun from the Billing page. */
    public const string BACK_LABEL = 'Back to Billing';

    /** The back link's words on a checkout begun from an invoice's own page. */
    public const string BACK_TO_INVOICE = 'Back to the invoice';

    /** The field a form that pays an invoice carries where it was sent from the invoice's own page. */
    public const string FROM_INVOICE = 'fromInvoice';

    /**
     * The page a form that pays an invoice leads back to: the invoice's own page where it was sent from
     * there, and the Billing page otherwise.
     *
     * @param  Request  $request  The form.
     * @param  UrlGenerator  $urls  The pages.
     * @param  string  $invoiceId  The invoice's id.
     */
    public static function backTo(Request $request, UrlGenerator $urls, string $invoiceId): string
    {
        return self::fromInvoice($request) ? $urls->route('portal.payments.invoice', ['invoiceId' => $invoiceId], false) : $urls->route('portal.payments', [], false);
    }

    /**
     * Whether the form was sent from the invoice's own page.
     *
     * @param  Request  $request  The form.
     */
    public static function fromInvoice(Request $request): bool
    {
        return $request->request->get(self::FROM_INVOICE) === '1';
    }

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
