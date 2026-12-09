<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\ClassDemand;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\SendClassRequestMessageRequest;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/classDemand/suggestions/{classRequestId}/messages`: Send, from the messages about a class
 * suggestion on the admin's side ({@see ShowSuggestionMessages}) (`sendClassRequestMessage`, docs/design.md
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
     * @param  string  $classRequestId  The suggestion.
     */
    public function __invoke(Request $request, string $classRequestId): RedirectResponse
    {
        $thread = $this->urls->route('admin.classDemand.suggestions.messages', ['classRequestId' => $classRequestId]);
        $sent = $this->api->sendClassRequestMessage($classRequestId, new SendClassRequestMessageRequest(FormInput::text($request, 'text')), FormInput::text($request, IdempotencyKeys::FIELD));
        if ($sent instanceof Refusal) {
            return $this->outcome->refused($request, $sent, 'sendClassRequestMessage', self::FORM, $thread);
        }

        return $this->outcome->done($request, $thread, 'Message sent');
    }
}
