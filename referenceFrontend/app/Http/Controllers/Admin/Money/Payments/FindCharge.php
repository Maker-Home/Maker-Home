<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Payments;

use App\Support\Admin\FormInput;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `GET /admin/charges?chargeId=…`: the Payments page's box that opens a charge by its id, as a line of
 * the system log names a stuck one (docs/design.md PAY-16): it goes on to the charge's own page, where
 * the id travels in the path, or back to the payments where what was typed is not an id. It calls
 * nothing.
 */
final readonly class FindCharge
{
    /**
     * @param  UrlGenerator  $urls  The charge's page and the payments.
     */
    public function __construct(private UrlGenerator $urls) {}

    /**
     * Go on.
     *
     * @param  Request  $request  The box, with `chargeId`.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $chargeId = FormInput::query($request, 'chargeId');
        if ($chargeId === null || preg_match(ListPayments::ID, $chargeId) !== 1) {
            return new RedirectResponse($this->urls->route('admin.payments.index', ['chargeNotAnId' => '1']), 303);
        }

        return new RedirectResponse($this->urls->route('admin.charges.show', ['chargeId' => $chargeId]), 303);
    }
}
