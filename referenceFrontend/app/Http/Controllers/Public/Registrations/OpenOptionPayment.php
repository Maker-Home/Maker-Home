<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Registrations;

use App\Http\Controllers\Portal\Registrations\OptionPayments;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `GET /optionPayment/{purchaseId}/open?secret=`: the address the code of a dearer option opens on the
 * person's own phone (docs/design.md EVT-44). It keeps the purchase's secret in this browser's session and
 * goes on to the purchase's page, so the secret stays in no address the browser keeps. A sign-in is asked first.
 */
final readonly class OpenOptionPayment
{
    /**
     * @param  OptionPayments  $payments  Keeps the secret.
     * @param  UrlGenerator  $urls  The purchase's page.
     */
    public function __construct(
        private OptionPayments $payments,
        private UrlGenerator $urls,
    ) {}

    /**
     * Keep the secret and go on.
     *
     * @param  Request  $request  The request, with the secret in its query.
     * @param  string  $purchaseId  The purchase, from the path.
     */
    public function __invoke(Request $request, string $purchaseId): RedirectResponse
    {
        $secret = FormInput::query($request, 'secret');
        if ($secret !== null && $secret !== '') {
            $this->payments->keep($purchaseId, $secret);
        }

        return new RedirectResponse($this->urls->route('optionPayment.show', ['purchaseId' => $purchaseId], false), 303);
    }
}
