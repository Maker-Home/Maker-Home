<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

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
 * `POST /portal/teaching/{sessionId}/registrations/{registrationId}/messages`: Send, from the messages about
 * a person's registration for a class the person teaches ({@see ShowTeachingMessages})
 * (`sendRegistrationMessage`, docs/design.md EVT-46). It sends the reply as typed, with the key the form
 * carries, so a second press sends once (API-4). Sent, it lands back on the thread, which shows it at the top;
 * refused, it goes back to the form in the server's words, what was typed kept.
 */
final readonly class SendTeachingMessage
{
    /** The name of the form. */
    public const string FORM = 'teachingMessage';

    /** What the thread says once the reply is sent. */
    public const string SENT = 'Reply sent';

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
     * @param  string  $sessionId  The class.
     * @param  string  $registrationId  The registration.
     */
    public function __invoke(Request $request, string $sessionId, string $registrationId): RedirectResponse
    {
        $thread = $this->urls->route('portal.teaching.messages', ['sessionId' => $sessionId, 'registrationId' => $registrationId]);
        $sent = $this->api->sendRegistrationMessage($registrationId, new SendRegistrationMessageRequest(FormInput::text($request, 'text')), FormInput::text($request, IdempotencyKeys::FIELD));
        if ($sent instanceof Refusal) {
            return $this->outcome->refused($request, $sent, 'sendRegistrationMessage', self::FORM, $thread);
        }

        return $this->outcome->done($request, $thread, self::SENT);
    }
}
