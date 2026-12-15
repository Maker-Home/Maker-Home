<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Sessions;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Programs\ChangeProgram;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/sessions/{sessionId}/registrations/{registrationId}/passes`: an admin who manages
 * registrations sends a person registered a new session pass, when theirs was lost (docs/design.md EVT-33,
 * `reissueRegistrationPass`). The server sends it to the address the confirmation went to, and the pass
 * sent before stops working. The row it was pressed on then says so ({@see self::sentTo()}). A refusal
 * comes back to the session's page in the server's words, in its row. Nothing of the pass passes through
 * here: the server answers the registration alone.
 */
final readonly class ReissueRegistrantPass
{
    /** The form's name on the session's page, as its refusal names it. */
    public const string FORM = 'reissueRegistrantPass';

    /** What the page and the row say once the server has taken it. */
    public const string DONE = 'Pass sent';

    /** The name under which the registration a new pass was sent for is kept for the page drawn next. */
    public const string SENT = 'registrantPassSent';

    /**
     * The name of one row's form, as its refusal names it and as its idempotency key is kept: each row
     * has its own.
     *
     * @param  string  $registrationId  The registration.
     */
    public static function form(string $registrationId): string
    {
        return self::FORM.'-'.$registrationId;
    }

    /**
     * The registration the last press sent a new pass for, which its row says; null for none.
     *
     * @param  AdminFeedback  $feedback  What the last press kept.
     */
    public static function sentTo(AdminFeedback $feedback): ?string
    {
        return $feedback->kept(self::SENT)['registrationId'] ?? null;
    }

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
     * Send a new pass.
     *
     * @param  Request  $request  The form, with its idempotency key.
     * @param  string  $sessionId  The session's id, from the path.
     * @param  string  $registrationId  The registration's id, from the path.
     */
    public function __invoke(Request $request, string $sessionId, string $registrationId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.sessions.show', ['sessionId' => $sessionId, ...ChangeProgram::listOf($request)]);
        $sent = $this->api->reissueRegistrationPass($registrationId, FormInput::filled($request, IdempotencyKeys::FIELD));
        if ($sent instanceof Refusal) {
            return $this->outcome->refused($request, $sent, 'reissueRegistrationPass', self::form($registrationId), $backTo);
        }
        $this->outcome->keep(self::SENT, ['registrationId' => $registrationId]);

        return $this->outcome->done($request, $backTo, self::DONE);
    }
}
