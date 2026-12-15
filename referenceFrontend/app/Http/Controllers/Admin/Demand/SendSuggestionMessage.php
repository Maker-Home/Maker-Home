<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Demand;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\SendSessionRequestMessageRequest;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/demand/suggestions/{sessionRequestId}/messages`: Send, from the messages about a class
 * suggestion on the admin's side ({@see ShowSuggestionMessages}) (`sendSessionRequestMessage`, docs/design.md
 * EVT-17): a steward's or an admin's message to the person who suggested it. It sends the message as typed, with
 * the key the form carries, so a second press sends once (API-4). Sent, it lands back on the thread; refused, it
 * goes back to the form in the server's words, what was typed kept.
 */
final readonly class SendSuggestionMessage
{
    /** The name of the form. */
    public const string FORM = 'stewardMessage';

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
     * @param  string  $sessionRequestId  The suggestion.
     */
    public function __invoke(Request $request, string $sessionRequestId): RedirectResponse
    {
        $thread = $this->urls->route('admin.demand.suggestions.messages', ['sessionRequestId' => $sessionRequestId]);
        $sent = $this->api->sendSessionRequestMessage($sessionRequestId, new SendSessionRequestMessageRequest(FormInput::text($request, 'text')), FormInput::text($request, IdempotencyKeys::FIELD));
        if ($sent instanceof Refusal) {
            return $this->outcome->refused($request, $sent, 'sendSessionRequestMessage', self::FORM, $thread);
        }

        return $this->outcome->done($request, $thread, 'Message sent');
    }
}
