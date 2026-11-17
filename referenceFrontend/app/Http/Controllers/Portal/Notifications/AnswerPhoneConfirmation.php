<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Notifications;

use App\ApiClient\AnswerPhoneConfirmationRequest;
use App\ApiClient\ApiClient;
use App\ApiClient\Person;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormInput;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/notifications/texts/confirmations/answers`: answer the code texted to the person's
 * phone number (docs/design.md MSG-9, D230, `answerPhoneConfirmation`). The code is a secret: it is
 * passed on in the call's body and kept nowhere here, and a refused one is not put back in its field
 * (App\Support\SecretFields). A right code confirms the number, and the form goes on to the wording. A
 * wrong code, or one that ran out, goes back to the code's step in the API's own words, where "Send a
 * new code" asks for another.
 */
final readonly class AnswerPhoneConfirmation
{
    /** The form's name on its page. */
    public const string FORM = 'answerPhoneConfirmation';

    /** The field of the code, a name the frontend never keeps a value of. */
    public const string CODE_FIELD = 'code';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Whose number it is.
     * @param  TextConsentSteps  $steps  Which step the form is at.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The form's page.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private TextConsentSteps $steps,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, with the code typed.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $page = $this->urls->route('portal.notifications.texts');
        $record = $this->person->record();
        if (! $record instanceof Person) {
            return $this->outcome->refused($request, $record ?? PortalRefusals::unreadable(), 'readPerson', self::FORM, $page);
        }
        $answered = $this->api->answerPhoneConfirmation($record->id, new AnswerPhoneConfirmationRequest(FormInput::text($request, self::CODE_FIELD)));
        if ($answered instanceof Refusal) {
            return $this->outcome->refused($request, $answered, 'answerPhoneConfirmation', self::FORM, $page);
        }
        if (! $answered->confirmed) {
            return new RedirectResponse($page, 303);
        }
        $this->steps->confirmed((string) $record->phone);

        return $this->outcome->done($request, $page, 'Your phone number is confirmed.');
    }
}
