<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Registrations;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Services\Portal\PortalPerson;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `POST /portal/registrations/calendarFeedAddress`: make the secret address of the person's own calendar
 * feed (docs/design.md EVT-14, API-23, `makeCalendarFeedAddress`), which stops the one before. It asks for
 * a recent reauthentication: the browser is sent back to the registrations page with the dialog, and the
 * form is sent again once it is given (App\Services\Admin\Reauthentications, D200). The address is a
 * credential: it is drawn in the card "Your calendar" on the page that answers this request and on no
 * other, and is never put in the session, a log line, a page's address or a later page; the page is not
 * stored (SEC-62).
 */
final readonly class MakeCalendarFeedAddress
{
    /** The form's name on the registrations page. */
    public const string FORM = 'makeCalendarFeedAddress';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Whose feed it is.
     * @param  FormOutcome  $outcome  Back to the registrations page, or on to give a reauthentication.
     * @param  UrlGenerator  $urls  The registrations page.
     * @param  ShowRegistrations  $page  The registrations page, drawn with the address in its card.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
        private ShowRegistrations $page,
    ) {}

    /**
     * Make the address and show it, once.
     *
     * @param  Request  $request  The form.
     */
    public function __invoke(Request $request): RedirectResponse|Response
    {
        $backTo = $this->urls->route('portal.registrations');
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->outcome->refused($request, $token ?? PortalRefusals::unreadable(), 'readCurrentToken', self::FORM, $backTo);
        }
        $made = $this->api->makeCalendarFeedAddress($token->person->id);
        if ($made instanceof Refusal) {
            return $this->outcome->refused($request, $made, 'makeCalendarFeedAddress', self::FORM, $backTo, ['personId' => $token->person->id]);
        }

        return $this->page->page($request, $made, 201);
    }
}
