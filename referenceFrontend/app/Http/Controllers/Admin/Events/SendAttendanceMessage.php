<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\SendRegistrationMessageRequest;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/events/{eventId}/attendance/meetings/{meetingId}/registrations/{eventRegistrationId}/messages`:
 * Send, from the messages about a registration on the admin's side ({@see ShowAttendanceMessages})
 * (`sendRegistrationMessage`, docs/design.md EVT-46): an admin's message, which tells the person's side and the
 * instructors. It sends it as typed, with the key the form carries, so a second press sends once (API-4).
 * Sent, it lands back on the thread; refused, it goes back to the form in the server's words, what was typed
 * kept.
 */
final readonly class SendAttendanceMessage
{
    /** The name of the form. */
    public const string FORM = 'attendanceMessage';

    /** What the thread says once the message is sent. */
    public const string SENT = 'Your message was sent.';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The thread.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request.
     * @param  string  $eventId  The event.
     * @param  string  $meetingId  The meeting the roster shows.
     * @param  string  $eventRegistrationId  The registration.
     */
    public function __invoke(Request $request, string $eventId, string $meetingId, string $eventRegistrationId): RedirectResponse
    {
        $thread = $this->urls->route('admin.events.attendance.messages', ['eventId' => $eventId, 'meetingId' => $meetingId, 'eventRegistrationId' => $eventRegistrationId]);
        $sent = $this->api->sendRegistrationMessage($eventRegistrationId, new SendRegistrationMessageRequest(FormInput::text($request, 'text')), FormInput::text($request, IdempotencyKeys::FIELD));
        if ($sent instanceof Refusal) {
            return $this->outcome->refused($request, $sent, 'sendRegistrationMessage', self::FORM, $thread);
        }

        return $this->outcome->done($request, $thread, self::SENT);
    }
}
