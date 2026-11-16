<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Notifications;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\GiveTextConsentRequest;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormInput;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /portal/notifications/texts`: agree to texts (docs/design.md MSG-9, D94, `giveTextConsent`), at
 * the number and under the version of the words the form showed. A number not confirmed as the person's,
 * or words changed since the form was drawn, are refused by the API; its words go back to the form's own
 * page, which then shows the words as they now stand. Agreed goes to the Notifications page, which says so.
 */
final readonly class GiveTextConsent
{
    /** The form's name on its page. */
    public const string FORM = 'giveTextConsent';

    /** The field of the number. */
    public const string PHONE_FIELD = 'phone';

    /** The field of the version of the words shown. */
    public const string VERSION_FIELD = 'wordingVersion';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Whose consent it is.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The Notifications page and the form's own page.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $backTo = $this->urls->route('portal.notifications.texts');
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->outcome->refused($request, $token ?? PortalRefusals::unreadable(), 'readCurrentToken', self::FORM, $backTo);
        }
        $given = $this->api->giveTextConsent($token->personId, new GiveTextConsentRequest(
            FormInput::text($request, self::PHONE_FIELD),
            FormInput::text($request, self::VERSION_FIELD),
        ));
        if ($given instanceof Refusal) {
            return $this->outcome->refused($request, $given, 'giveTextConsent', self::FORM, $backTo);
        }

        return $this->outcome->done($request, $this->urls->route('portal.notifications'), 'You agreed to texts at '.($given->phone ?? FormInput::text($request, self::PHONE_FIELD)).'.');
    }
}
