<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Accounts;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Money\MoneyForms;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\Lists\OpenedFrom;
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
 * A person who may not confirm a payout, whose Confirm the payout is drawn disabled, is refused here before
 * anything is sent, where the press is posted anyway. Back on the order's page, where it was opened from kept as the press carries it ({@see OpenedFrom::keptOrSent()}),
 * so its way back and stepping stay.
 */
final readonly class ConfirmPayout
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The order's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  CurrentPerson  $access  What the person may do.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private CurrentPerson $access,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The press, with its idempotency key.
     * @param  string  $creditPayoutOrderId  The order's id, from the path.
     */
    public function __invoke(Request $request, string $creditPayoutOrderId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.creditPayouts.show', ['creditPayoutOrderId' => $creditPayoutOrderId, ...OpenedFrom::keptOrSent($request)]);
        if ($this->access->knownNotPermitted('confirmCreditPayout')) {
            return $this->outcome->notPermitted($request, ShowPayoutOrder::CONFIRM_FORM, $backTo);
        }
        $confirmed = $this->api->confirmCreditPayout($creditPayoutOrderId, MoneyForms::key($request));
        if ($confirmed instanceof Refusal) {
            return $this->outcome->refused($request, $confirmed, 'confirmCreditPayout', ShowPayoutOrder::CONFIRM_FORM, $backTo, ['creditPayoutOrderId' => $creditPayoutOrderId]);
        }

        return $this->outcome->done($request, $backTo, 'The payout is confirmed, and '.$confirmed->payer->name.'\'s credit is spent by '.MoneyWords::money($confirmed->amount).'.');
    }
}
