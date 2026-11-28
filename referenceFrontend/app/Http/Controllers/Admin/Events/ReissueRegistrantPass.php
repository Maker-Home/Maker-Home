<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Courses\ChangeCourse;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/events/{eventId}/registrations/{eventRegistrationId}/passes`: an admin who manages
 * registrations sends a person registered a new class pass, when theirs was lost (docs/design.md EVT-33,
 * `reissueRegistrationPass`). The server sends it to the address the confirmation went to, and the pass
 * sent before stops working. The row it was pressed on then says so ({@see self::sentTo()}). A refusal
 * comes back to the event's page in the server's words, in its row. Nothing of the pass passes through
 * here: the server answers the registration alone.
 */
final readonly class ReissueRegistrantPass
{
    /** The form's name on the event's page, as its refusal names it. */
    public const string FORM = 'reissueRegistrantPass';

    /** What the page and the row say once the server has taken it. */
    public const string DONE = 'A new pass is on its way.';

    /** The name under which the registration a new pass was sent for is kept for the page drawn next. */
    public const string SENT = 'registrantPassSent';

    /**
     * The name of one row's form, as its refusal names it and as its idempotency key is kept: each row
     * has its own.
     *
     * @param  string  $eventRegistrationId  The registration.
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
     * @param  FormOutcome  $outcome  Back to the event's page.
     * @param  AdminFeedback  $feedback  The row the press was made on, for the page drawn next.
     * @param  UrlGenerator  $urls  The event's page.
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
     * @param  string  $eventId  The event's id, from the path.
     * @param  string  $eventRegistrationId  The registration's id, from the path.
     */
    public function __invoke(Request $request, string $eventId, string $eventRegistrationId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.events.show', ['eventId' => $eventId, ...ChangeCourse::listOf($request)]);
        $sent = $this->api->reissueRegistrationPass($eventRegistrationId, FormInput::filled($request, IdempotencyKeys::FIELD));
        if ($sent instanceof Refusal) {
            return $this->outcome->refused($request, $sent, 'reissueRegistrationPass', self::form($eventRegistrationId), $backTo);
        }
        $this->feedback->keep(self::SENT, ['registrationId' => $eventRegistrationId]);

        return $this->outcome->done($request, $backTo, self::DONE);
    }
}
