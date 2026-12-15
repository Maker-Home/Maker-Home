<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Sessions;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Programs\ChangeProgram;
use App\Services\Admin\FormOutcome;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/sessions/{sessionId}/holds/{purchaseId}/cancellation`: an admin who manages registrations lets
 * a hold of seats go (docs/design.md EVT-6, SEC-13, `cancelSessionPurchase`), so its seats are free at once.
 * A second press is answered as the first. A refusal, a payment going through among them, comes back to
 * the session's page in the server's words, beside the card.
 */
final readonly class LetHoldGo
{
    /** The form's name on the session's page, as its refusal names it. */
    public const string FORM = 'letHoldGo';

    /** What the page says once the hold is let go. */
    public const string DONE = 'The hold is released, and its seats are free.';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Back to the session's page.
     * @param  UrlGenerator  $urls  The session's page.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Let it go.
     *
     * @param  Request  $request  The form.
     * @param  string  $sessionId  The session's id, from the path.
     * @param  string  $purchaseId  The purchase's id, from the path.
     */
    public function __invoke(Request $request, string $sessionId, string $purchaseId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.sessions.show', ['sessionId' => $sessionId, ...ChangeProgram::listOf($request)]);
        $canceled = $this->api->cancelSessionPurchase($sessionId, $purchaseId);
        if ($canceled instanceof Refusal) {
            return $this->outcome->refused($request, $canceled, 'cancelSessionPurchase', self::FORM, $backTo);
        }

        return $this->outcome->shown($request, $backTo, ShowSession::HOLDS);
    }
}
