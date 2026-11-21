<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\InstructorPay;

use App\ApiClient\ApiClient;
use App\ApiClient\CorrectInstructorEarningRequest;
use App\ApiClient\CorrectInstructorEarningRequestAmount;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Money\MoneyForms;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\MoneyAmount;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/instructorPay/classes/{eventId}/earnings/{instructorEarningId}/corrections`: Change
 * amount's Save (docs/design.md INS-5, correctInstructorEarning): the figure the instructor is to have for
 * the class in all, nothing allowed, and the reason, with the key the form carries, and back to the
 * Waiting tab at the page it was opened from (`cursor`, which the form carries), from which the server
 * has taken every waiting line of that instructor's for the class. An
 * amount that cannot be read, or no reason, is marked and nothing is sent. The API asks a recent
 * reauthentication, so the dialog may be drawn over the form's page; a refusal goes back to the form in
 * the API's words, a fault of the amount or its currency beside Amount.
 */
final readonly class ChangeEarningAmount
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The form and the tab.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  MoneyForms  $forms  A field that cannot be sent.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
        private MoneyForms $forms,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, with `amount`, `reason`, the currency, the idempotency key and the tab's page.
     * @param  string  $eventId  The class, from the path.
     * @param  string  $instructorEarningId  The line, from the path.
     */
    public function __invoke(Request $request, string $eventId, string $instructorEarningId): RedirectResponse
    {
        $cursor = InstructorPayTabs::cursorOf($request);
        $backTo = $this->urls->route('admin.instructorPay.amount', array_filter(['eventId' => $eventId, 'instructorEarningId' => $instructorEarningId, 'cursor' => $cursor]));
        $currency = MoneyForms::currency($request);
        $typed = FormInput::filled($request, 'amount');
        $amount = $typed === null ? null : MoneyAmount::minorUnits($typed, $currency);
        $reason = FormInput::text($request, 'reason');
        $faults = array_filter([
            'amount.amount' => $amount === null ? self::amountFault($currency) : null,
            'reason' => $reason === '' ? 'Give the reason.' : null,
        ]);
        if ($amount === null || $reason === '') {
            return $this->forms->notSent($request, ShowChangeEarningAmount::FORM, $backTo, $faults);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'correctInstructorEarning', ShowChangeEarningAmount::FORM, $backTo);
        }
        $corrected = $this->api->correctInstructorEarning($instructorEarningId, new CorrectInstructorEarningRequest(new CorrectInstructorEarningRequestAmount($amount, $currency), $reason), MoneyForms::key($request), $etag);
        if ($corrected instanceof Refusal) {
            return $this->outcome->refused($request, $corrected, 'correctInstructorEarning', ShowChangeEarningAmount::FORM, $backTo, ['instructorEarningId' => $instructorEarningId]);
        }

        return $this->outcome->done($request, InstructorPayTabs::atPage($this->urls->route('admin.instructorPay.index'), $cursor),
            $corrected->instructor->name.'\'s pay for '.$corrected->event->title.' is set and approved.');
    }

    /**
     * What the amount says where it holds no amount: nothing is allowed.
     *
     * @param  string  $currency  The currency it is typed in.
     */
    private static function amountFault(string $currency): string
    {
        $decimals = MoneyAmount::decimals($currency);

        return $decimals === 0 ? 'Enter a whole amount, 0 or more.' : 'Enter an amount of 0 or more, such as 25.00, with at most '.$decimals.' decimal places.';
    }
}
