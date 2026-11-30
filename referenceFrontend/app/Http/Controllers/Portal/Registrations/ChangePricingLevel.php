<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Registrations;

use App\ApiClient\ApiClient;
use App\ApiClient\ChangeEventRegistrationPricingLevelRequest;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\Http\Controllers\Public\Events\ChargeOutcome;
use App\Http\Controllers\Public\Events\ChargeWait;
use App\Services\Admin\FormOutcome;
use App\Services\Checkout\PurchaseCheckouts;
use App\Services\Purchases\KeptPurchase;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RecordTags;
use App\Support\Api\ShownRefusal;
use App\Support\Payments\AmountShown;
use App\Support\Portal\OptionChangeWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/registrations/{eventRegistrationId}/option`: the press of Change option
 * (docs/design.md EVT-44, W-134, `changeEventRegistrationPricingLevel`). Where the new option costs the same
 * or less, the server changes it at once, and the page it was opened from says so, with what goes back, in
 * the server's amounts. Where it costs more, the server answers a purchase of the difference: a person's own
 * press goes on to the checkout page, which comes back to their registrations once it is paid; an admin's or
 * an instructor's goes on to the page that shows the code the person scans to pay on their own phone
 * ({@see ShowOptionPaymentCode}). Until it is paid the registration keeps its option. The form's key is sent
 * once, and a refusal goes back to the form in the server's words.
 *
 * Where the form chose the saved card, a person's own or, by an admin, the payer's (PAY-19), the press sends
 * the amount the page drew for that option as `expectedTotal`, so the card is charged only that, and the
 * server charges it at once and answers the charge: the press waits for it a few reads ({@see ChargeWait}),
 * then says the option is changed, that the card was not charged and the option stayed, or that the
 * payment is still going through. An admin is asked a recent reauthentication by the server, and the
 * dialog is drawn over the form.
 */
final readonly class ChangePricingLevel
{
    /** The name of the form, for a refusal shown on it. */
    public const string FORM = 'changeOption';

    /** The form's field that names the option chosen. */
    public const string FIELD = 'pricingLevelId';

    /** The code the form's refusal carries where the saved card was not charged. */
    public const string NOT_CHARGED = 'cardNotCharged';

    /** What the checkout page's way back says. */
    public const string BACK_LABEL = 'Back to your registrations';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  PurchaseCheckouts  $checkouts  The start of the checkout of a dearer option.
     * @param  OptionPayments  $payments  The secret of a purchase whose code the person scans.
     * @param  UrlGenerator  $urls  The pages.
     * @param  ChargeWait  $charges  The wait for the charge of the saved card.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private PurchaseCheckouts $checkouts,
        private OptionPayments $payments,
        private UrlGenerator $urls,
        private ChargeWait $charges,
    ) {}

    /**
     * Change it.
     *
     * @param  Request  $request  The form: the option, the page it was opened from, its idempotency key and the registration's tag.
     * @param  string  $eventRegistrationId  The registration, from the path.
     */
    public function __invoke(Request $request, string $eventRegistrationId): RedirectResponse
    {
        $place = OptionChangePlace::tryFrom(FormInput::text($request, OptionChangePlace::FIELD)) ?? OptionChangePlace::Registrations;
        $formPage = $this->urls->route('portal.registrations.option', ['eventRegistrationId' => $eventRegistrationId, OptionChangePlace::FIELD => $place->value], false);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'changeEventRegistrationPricingLevel', self::FORM, $formPage);
        }
        $key = FormInput::text($request, IdempotencyKeys::FIELD);
        $levelId = FormInput::text($request, self::FIELD);
        $payWith = FormInput::text($request, OptionChangeWords::PAY_WITH);
        $carried = FormInput::group($request, OptionChangeWords::SHOWN)[$levelId] ?? null;
        $shown = in_array($payWith, [OptionChangeWords::SAVED, OptionChangeWords::CHARGE], true) && is_string($carried) ? AmountShown::sent($carried) : null;
        $changed = $this->api->changeEventRegistrationPricingLevel($eventRegistrationId, new ChangeEventRegistrationPricingLevelRequest($levelId, $shown ?? Omitted::Field), $key, $etag);
        if ($changed instanceof Refusal) {
            return $this->outcome->refused($request, $changed, 'changeEventRegistrationPricingLevel', self::FORM, $formPage, ['eventRegistrationId' => $eventRegistrationId]);
        }
        [$route, $parameters] = $place->back($changed->registration->event->id);
        $backTo = $this->urls->route($route, $parameters, false);
        if ($changed->charge !== null) {
            $outcome = $this->charges->settle($changed->charge);

            return match (true) {
                $outcome->state === ChargeOutcome::TAKEN_STATE => $this->outcome->done($request, $backTo, OptionChangeWords::CHARGED),
                $outcome->words !== null => $this->outcome->refusedShown($request, new ShownRefusal(self::NOT_CHARGED, OptionChangeWords::NOT_CHARGED), self::FORM, $formPage),
                default => $this->outcome->done($request, $backTo, OptionChangeWords::WAITING),
            };
        }
        $started = $changed->purchase;
        if ($started === null) {
            return $this->outcome->done($request, $backTo, OptionChangeWords::done($changed));
        }
        if ($place->paidByCode()) {
            $this->payments->keep($started->purchase->id, $started->secret);

            return $this->outcome->to($this->urls->route('portal.registrations.optionCode', ['purchaseId' => $started->purchase->id, OptionChangePlace::FIELD => $place->value, OptionChangePlace::EVENT => $changed->registration->event->id], false));
        }
        $checkout = $this->checkouts->start($this->api, $request, new KeptPurchase($started->purchase->id, $started->secret, true), AmountShown::answered($started->purchase->amountDue), $started->purchase, $backTo, self::BACK_LABEL, $key.'-checkout');

        return is_string($checkout)
            ? $this->outcome->to($checkout)
            : $this->outcome->refused($request, $checkout, 'startPurchaseCheckout', self::FORM, $formPage);
    }
}
