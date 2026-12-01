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
 * `DELETE /admin/sessions/people/{personId}`: sign another person out everywhere (`endAllSignInSessions`,
 * docs/design.md SEC-21), from the head of the person's Sign-ins and tokens card behind an "are you sure",
 * which the browser goes back to. Every token issued under each session ends, and the phones set up for
 * their badge stop working; their personal tokens keep working, each revoked by itself (API-18). It never
 * signs this browser out: the card is not drawn on the admin's own record. A refusal is drawn at the top
 * of the card in the API's words.
 */
final readonly class EndPersonSignInSessions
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
     * End every session.
     *
     * @param  Request  $request  The form.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): RedirectResponse
    {
        $backTo = $this->pages->person($personId, OpenedFrom::keptOrSent($request));
        $ended = $this->api->endAllSignInSessions($personId);
        if ($ended instanceof Refusal) {
            return $this->outcome->refused($request, $ended, 'endAllSignInSessions', PersonSignIns::FORM, $backTo, ['personId' => $personId]);
        }

        return $this->outcome->done($request, $backTo, 'They are signed out everywhere.');
    }
}
