<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Notifications;

use App\ApiClient\ApiClient;
use App\ApiClient\Person;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/notifications/texts/confirmations`: ask for a code texted to the person's own phone
 * number (docs/design.md MSG-9, D230, `beginPhoneConfirmation`), from Continue on the form's first step
 * and from "Send a new code" on its second. A number the API answers as confirmed already goes straight
 * to the wording, and nothing is texted; otherwise the form asks for the code. The form carries the
 * idempotency key its page drew, so a press repeated after an unsure answer texts no second code. A
 * refusal, a limit on asking among them, goes back to the form in the API's own words. Every answer
 * leads back to the form's one page, so a modal opened there draws the next step in itself.
 */
final readonly class BeginPhoneConfirmation
{
    /** The form's name on its page, for Continue and for "Send a new code" alike. */
    public const string FORM = 'beginPhoneConfirmation';

    /** What the page says once a new code was texted in place of an earlier one. */
    public const string SENT_AGAIN = 'A new code is on its way. The code before it no longer works.';

    /** The field that says the press asks for a code in place of an earlier one. */
    public const string AGAIN_FIELD = 'again';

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
     * Ask for it.
     *
     * @param  Request  $request  The form, with its idempotency key.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $page = $this->urls->route('portal.notifications.texts');
        $record = $this->person->record();
        if (! $record instanceof Person) {
            return $this->outcome->refused($request, $record ?? PortalRefusals::unreadable(), 'readPerson', self::FORM, $page);
        }
        $asked = $this->api->beginPhoneConfirmation($record->id, FormInput::filled($request, IdempotencyKeys::FIELD));
        if ($asked instanceof Refusal) {
            return $this->outcome->refused($request, $asked, 'beginPhoneConfirmation', self::FORM, $page);
        }
        $phone = (string) $record->phone;
        if ($asked->confirmed) {
            $this->steps->confirmed($phone);

            return new RedirectResponse($page, 303);
        }
        $this->steps->codeSent($phone, $asked->phone);
        if (FormInput::filled($request, self::AGAIN_FIELD) !== null) {
            return $this->outcome->done($request, $page, self::SENT_AGAIN);
        }

        return new RedirectResponse($page, 303);
    }
}
