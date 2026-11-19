<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Registrations;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/registrations/{eventRegistrationId}/passes`: the person sends themself, or their child, a
 * new class pass for one of their registrations from their page of registrations (docs/design.md EVT-33,
 * `reissueRegistrationPass`), and goes back to it. The server sends it to the address the confirmation
 * went to, and the pass sent before stops working. The row it was pressed on then says so
 * ({@see self::sentTo()}). Each row's box is a form of its own ({@see self::form()}), so its refusal, and
 * the idempotency key kept after an unsure one, are its own. Nothing of the pass passes through here: the
 * server answers the registration alone.
 */
final readonly class ReissuePass
{
    /** The form's name on the page of registrations, as its refusal names it. */
    public const string FORM = 'reissuePass';

    /** What the page and the row say once the server has taken it. */
    public const string DONE = 'A new pass is on its way. The one you had no longer works.';

    /** The name under which the registration a new pass was sent for is kept for the page drawn next. */
    public const string SENT = 'passSent';

    /**
     * The name of one registration's box, as its refusal names it.
     *
     * @param  string  $eventRegistrationId  The registration's id.
     */
    public static function form(string $eventRegistrationId): string
    {
        return self::FORM.'-'.$eventRegistrationId;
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
     * @param  FormOutcome  $outcome  Back to the page.
     * @param  AdminFeedback  $feedback  The row the press was made on, for the page drawn next.
     * @param  UrlGenerator  $urls  The page of registrations.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private AdminFeedback $feedback,
        private UrlGenerator $urls,
    ) {}

    /**
     * Send a new pass.
     *
     * @param  Request  $request  The form, with its idempotency key.
     * @param  string  $eventRegistrationId  The registration's id, from the path.
     */
    public function __invoke(Request $request, string $eventRegistrationId): RedirectResponse
    {
        $backTo = $this->urls->route('portal.registrations');
        $sent = $this->api->reissueRegistrationPass($eventRegistrationId, FormInput::filled($request, IdempotencyKeys::FIELD));
        if ($sent instanceof Refusal) {
            return $this->outcome->refused($request, $sent, 'reissueRegistrationPass', self::form($eventRegistrationId), $backTo);
        }
        $this->feedback->keep(self::SENT, ['registrationId' => $eventRegistrationId]);

        return $this->outcome->done($request, $backTo, self::DONE);
    }
}
