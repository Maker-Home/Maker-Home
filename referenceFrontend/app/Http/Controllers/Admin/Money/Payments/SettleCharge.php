<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Payments;

use App\ApiClient\ApiClient;
use App\ApiClient\Omitted;
use App\ApiClient\PaymentsHandSettlement;
use App\ApiClient\Refusal;
use App\ApiClient\SettleChargeByHandRequest;
use App\Http\Controllers\Admin\Money\MoneyForms;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/charges/{chargeId}/handSettlement`: settle a stuck charge by hand (docs/design.md PAY-16,
 * settleChargeByHand), from its form. Taken sends the company's id for the charge and the day; not taken
 * sends neither, whatever was typed. A choice not made, or a day that is not one, is marked and nothing
 * is sent. The API asks a recent reauthentication, so the dialog may be drawn over the form's page.
 * Back on the charge's page, where it was opened from kept as the press carries it ({@see OpenedFrom::keptOrSent()}), so its
 * way back and its stepping stand.
 * The press goes with the version tag of the record the form was drawn from ({@see RecordTags}), and a
 * change made since is refused in the server's words.
 */
final readonly class SettleCharge
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The form and the charge's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  CurrentPerson  $access  Whether the person is known not to be allowed the press.
     * @param  MoneyForms  $forms  A field that cannot be sent.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private CurrentPerson $access,
        private MoneyForms $forms,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, with `outcome`, `companyReference` and `takenOn`.
     * @param  string  $chargeId  The charge's id, from the path.
     */
    public function __invoke(Request $request, string $chargeId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.charges.settle', ['chargeId' => $chargeId, ...OpenedFrom::keptOrSent($request)]);
        if ($this->access->knownNotPermitted('settleChargeByHand')) {
            return $this->outcome->notPermitted($request, ShowSettleCharge::FORM, $backTo);
        }
        $outcome = PaymentsHandSettlement::tryFrom(FormInput::text($request, 'outcome'));
        if ($outcome === null) {
            return $this->forms->notSent($request, ShowSettleCharge::FORM, $backTo, ['outcome' => 'Choose what the payment company\'s records show.']);
        }
        $taken = $outcome === PaymentsHandSettlement::Taken;
        $day = MoneyForms::day($request, 'takenOn');
        if ($taken && $day === null) {
            return $this->forms->notSent($request, ShowSettleCharge::FORM, $backTo, ['takenOn' => 'Enter the day the payment company charged it.']);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'settleChargeByHand', ShowSettleCharge::FORM, $backTo);
        }
        $settled = $this->api->settleChargeByHand($chargeId, new SettleChargeByHandRequest(
            $outcome,
            $taken ? FormInput::text($request, 'companyReference') : Omitted::Field,
            $taken ? $day : Omitted::Field,
        ), MoneyForms::key($request), $etag);
        if ($settled instanceof Refusal) {
            return $this->outcome->refused($request, $settled, 'settleChargeByHand', ShowSettleCharge::FORM, $backTo, ['chargeId' => $chargeId]);
        }

        $page = $this->urls->route('admin.charges.show', ['chargeId' => $chargeId, ...OpenedFrom::keptOrSent($request)]);

        return $this->outcome->done($request, $page,
            $taken ? 'The charge is recorded as paid, and its payment is on the ledger.' : 'The charge is recorded as not charged. What it was paying can be paid again.');
    }
}
