<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\SendEventMessageRequest;
use App\ApiClient\SendEventMessageRequestChannels;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/teaching/{eventId}/message`: Send, from Message the class ({@see ShowClassMessage})
 * (`sendEventMessage`, docs/design.md EVT-11). It sends the subject and the message as typed, by email,
 * with the key the form carries, so a second press sends once (API-4); the server names the people it goes
 * to. Sent, it lands on the class's card, which says so once; refused, it goes back to the form in the
 * server's words, at the field it names or above the form, what was typed kept. Nothing else sends it.
 */
final readonly class SendClassMessage
{
    /** The name of the form Message the class. */
    public const string FORM = 'classMessage';

    /** What the card says once the message is sent. */
    public const string SENT = 'Your message is on its way to the people registered.';

    /**
     * @param  ApiClient  $api  The API.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  UrlGenerator  $urls  The form's page and the class's card.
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
     * @param  string  $eventId  The class.
     */
    public function __invoke(Request $request, string $eventId): RedirectResponse
    {
        $sent = $this->api->sendEventMessage(
            $eventId,
            new SendEventMessageRequest(FormInput::text($request, 'subject'), FormInput::text($request, 'body'), [SendEventMessageRequestChannels::Email]),
            FormInput::text($request, IdempotencyKeys::FIELD),
        );
        if ($sent instanceof Refusal) {
            return $this->outcome->refused($request, $sent, 'sendEventMessage', self::FORM, $this->urls->route('portal.teaching.message', ['eventId' => $eventId]));
        }

        return $this->outcome->done($request, $this->urls->route('portal.teaching.class', ['eventId' => $eventId]), self::SENT);
    }
}
