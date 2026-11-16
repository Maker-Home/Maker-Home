<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Accounts;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Money\MoneyForms;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\MoneyWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/creditPayouts/{creditPayoutOrderId}/confirmation`: confirm a payout ordered
 * (docs/design.md PAY-41, SEC-59, confirmCreditPayout), so the person's credit is spent by its amount.
 * The API asks a recent reauthentication, whose dialog names the amount and the person, so the first
 * answer may draw it over the order's page, and its one answer sends the press again. A confirmation
 * never given spends nothing. Back on the order's page.
 */
final readonly class ConfirmPayout
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The order's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The press, with its idempotency key.
     * @param  string  $creditPayoutOrderId  The order's id, from the path.
     */
    public function __invoke(Request $request, string $creditPayoutOrderId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.creditPayouts.show', ['creditPayoutOrderId' => $creditPayoutOrderId]);
        $confirmed = $this->api->confirmCreditPayout($creditPayoutOrderId, MoneyForms::key($request));
        if ($confirmed instanceof Refusal) {
            return $this->outcome->refused($request, $confirmed, 'confirmCreditPayout', ShowPayoutOrder::CONFIRM_FORM, $backTo, ['creditPayoutOrderId' => $creditPayoutOrderId]);
        }

        return $this->outcome->done($request, $backTo, 'The payout is confirmed, and '.$confirmed->payer->name.'\'s credit is spent by '.MoneyWords::money($confirmed->amount).'.');
    }
}
