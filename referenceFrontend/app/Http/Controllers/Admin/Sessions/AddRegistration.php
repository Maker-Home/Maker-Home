<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Sessions;

use App\ApiClient\ApiClient;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\RegisterPersonForSessionRequest;
use App\Http\Controllers\Admin\Programs\ChangeProgram;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/sessions/{sessionId}/registrations/{personId}`: an admin registers a person for a session, with
 * a reason, at no charge or with an invoice left for them to pay (docs/design.md ADM-1,
 * `registerPersonForSession`). The server runs every check a person's own registering runs, and charges
 * nobody's saved method. The form carries the idempotency key its page drew, so a second press registers
 * once. Registered, the admin goes back to the session's page with the sentence; refused, back to the form
 * with the server's words and what was typed.
 */
final readonly class AddRegistration
{
    /** What the session's page says once the person is registered. */
    public const string DONE = 'The person is registered.';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The session's page and the form's.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Register the person.
     *
     * @param  Request  $request  The form: the reason, the charge chosen and the idempotency key.
     * @param  string  $sessionId  The session's id, from the path.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $sessionId, string $personId): RedirectResponse
    {
        $made = $this->api->registerPersonForSession($sessionId, new RegisterPersonForSessionRequest(
            $personId,
            FormInput::text($request, 'reason'),
            FormInput::text($request, 'charge') !== 'invoice',
            // The pricing level chosen where the session offers several (EVT-43); left out where it offers one.
            pricingLevelId: FormInput::filled($request, 'pricingLevelId') ?? Omitted::Field,
        ), FormInput::text($request, IdempotencyKeys::FIELD));
        if ($made instanceof Refusal) {
            return $this->outcome->refused($request, $made, 'registerPersonForSession', ShowAddRegistration::FORM, $this->urls->route('admin.sessions.registrations.new', ['sessionId' => $sessionId, 'personId' => $personId, ...ChangeProgram::listOf($request)]));
        }

        return $this->outcome->shown($request, $this->urls->route('admin.sessions.show', ['sessionId' => $sessionId, ...ChangeProgram::listOf($request)]), ShowSession::REGISTRATIONS);
    }
}
