<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\Lists\OpenedFrom;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /admin/sessions/people/{personId}/signInSessions/{signInSessionId}`: end one of another
 * person's sign-in sessions, and every token issued under it (`endSignInSession`, docs/design.md SEC-21),
 * behind an "are you sure" on its row of the person's Sign-ins and tokens card, which the browser goes
 * back to. It never signs this browser out: the card is not drawn on the admin's own record. A refusal is
 * drawn at the top of the card in the API's words.
 */
final readonly class EndPersonSignInSession
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  PersonPages  $pages  The person's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private PersonPages $pages,
        private FormOutcome $outcome,
    ) {}

    /**
     * End the session.
     *
     * @param  Request  $request  The form.
     * @param  string  $personId  The person's id, from the path.
     * @param  string  $signInSessionId  The session's id, from the path.
     */
    public function __invoke(Request $request, string $personId, string $signInSessionId): RedirectResponse
    {
        $backTo = $this->pages->person($personId, OpenedFrom::keptOrSent($request));
        $ended = $this->api->endSignInSession($personId, $signInSessionId);
        if ($ended instanceof Refusal) {
            return $this->outcome->refused($request, $ended, 'endSignInSession', PersonSignIns::FORM, $backTo, ['personId' => $personId, 'signInSessionId' => $signInSessionId]);
        }

        return $this->outcome->done($request, $backTo, 'That device is signed out.');
    }
}
