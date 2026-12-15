<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\SendSessionMessageRequest;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/teaching/{sessionId}/message`: Send, from Message the class ({@see ShowSessionMessage})
 * (`sendSessionMessage`, docs/design.md EVT-11). It sends the subject and the message as typed, with the key
 * the form carries, so a second press sends once (API-4); the server tells the people registered on the
 * channels each chose. Sent, it lands on the class's card, which says so once; refused, it goes back to the form in the
 * server's words, at the field it names or above the form, what was typed kept. Nothing else sends it.
 */
final readonly class SendSessionMessage
{
    /** The name of the form Message the class. */
    public const string FORM = 'sessionMessage';

    /** What the card says once the message is sent. */
    public const string SENT = 'Message sent';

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
     * @param  string  $sessionId  The class.
     */
    public function __invoke(Request $request, string $sessionId): RedirectResponse
    {
        $sent = $this->api->sendSessionMessage(
            $sessionId,
            new SendSessionMessageRequest(FormInput::text($request, 'subject'), FormInput::text($request, 'body')),
            FormInput::text($request, IdempotencyKeys::FIELD),
        );
        if ($sent instanceof Refusal) {
            return $this->outcome->refused($request, $sent, 'sendSessionMessage', self::FORM, $this->urls->route('portal.teaching.message', ['sessionId' => $sessionId]));
        }

        return $this->outcome->done($request, $this->urls->route('portal.teaching.session', ['sessionId' => $sessionId]), self::SENT);
    }
}
