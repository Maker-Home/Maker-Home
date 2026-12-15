<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Classes;

use App\ApiClient\ApiClient;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\ApiClient\RequestSessionRequest;
use App\Services\Admin\FormOutcome;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/classes/{programId}/requests`: Submit, on a program's page ({@see ShowProgram}), which asks
 * for a class of the program with the days and the times ticked (`requestSession`, docs/design.md EVT-17).
 * It comes back to the program's page, which says "Interest saved" once; a refusal is drawn on the form in
 * the server's words, with the boxes kept. The form carries the key its page drew, so a second press
 * asks once (API-4).
 */
final readonly class RequestSession
{
    /** The form's name on the program's page. */
    public const string FORM = 'requestSession';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Who is asking.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The program's page.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Ask.
     *
     * @param  Request  $request  The form, with its idempotency key.
     * @param  string  $programId  The program, from the path.
     */
    public function __invoke(Request $request, string $programId): RedirectResponse
    {
        $page = $this->urls->route('portal.classes.program', ['programId' => $programId]);
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->outcome->refused($request, $token ?? PortalRefusals::unreadable(), 'readCurrentToken', self::FORM, $page);
        }
        $asked = $this->api->requestSession($token->person->id, new RequestSessionRequest(
            programId: $programId,
            weekdays: SuitingTimes::weekdays($request),
            timesOfDay: SuitingTimes::timesOfDay($request),
        ), FormInput::text($request, IdempotencyKeys::FIELD));
        if ($asked instanceof Refusal) {
            return $this->outcome->refused($request, $asked, 'requestSession', self::FORM, $page);
        }

        return $this->outcome->done($request, $page, 'Interest saved');
    }
}
