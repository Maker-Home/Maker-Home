<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Onboarding;

use App\ApiClient\ApiClient;
use App\ApiClient\AssignAccessCardRequest;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\People\AssignAccessCard;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Portal\OnboardingFrom;
use App\Support\Portal\OnboardingWords;
use App\Support\SecretFields;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/onboarding/{personId}/access-cards`: assign an access card to the person at onboarding
 * (docs/design.md MEM-22, ACC-6, ACC-18, assignAccessCard), from {@see ShowAssignCard}. The number is sent
 * exactly as it was held to the desk reader or typed, and the server says whether it is a card assigned
 * already, and whether the caller may assign one. The number is a member's secret
 * ({@see SecretFields::CARD_NAMES}): it is never flashed back into the form, and the dev bar masks it in
 * the call. A name left empty is not sent, and the server calls the card Card.
 *
 * The operation asks a recent reauthentication, so the first answer may draw the dialog that confirms it
 * is you, whose one answer sends the form again. Saved, the browser goes to the person's page, whose steps
 * a modal's save redraws in place, with "Card assigned."; a refusal goes back to the form in the server's
 * words, beside the field it names.
 */
final readonly class AssignCard
{
    /** The form's name on its page. */
    public const string FORM = 'onboardingAccessCard';

    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The person's page and the form's.
     * @param  FormOutcome  $outcome  Where the browser goes after the API's answer.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, with `cardNumber` and `name`.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): RedirectResponse
    {
        // No idempotency key: assignAccessCard takes none, since a repeat for the same person answers the
        // card as it stands and assigns nothing twice.
        $assigned = $this->api->assignAccessCard($personId, new AssignAccessCardRequest(
            FormInput::text($request, AssignAccessCard::NUMBER),
            FormInput::filled($request, 'name') ?? Omitted::Field,
            Omitted::Field,
        ));
        if ($assigned instanceof Refusal) {
            return $this->outcome->refused($request, $assigned, 'assignAccessCard', self::FORM,
                $this->urls->route('portal.onboarding.accessCards.create', ['personId' => $personId, ...OnboardingFrom::query($request)]), ['personId' => $personId]);
        }

        return $this->outcome->done($request, $this->urls->route('portal.onboarding.person', ['personId' => $personId, ...OnboardingFrom::query($request)]), OnboardingWords::CARD_ASSIGNED);
    }
}
