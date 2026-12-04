<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\AdminMessageSentAs;
use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\SendAdminMessageRequest;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\OpenedFrom;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/people/{personId}/adminMessages`: send an admin's message to a person (docs/design.md ADM-2,
 * `sendAdminMessage`), from Message ({@see ShowSendAdminMessage}), as typed and as the sender chosen, with the key the form carries,
 * so a second press sends once (API-4). Sent, the browser goes to the Messages section of the person's page,
 * whose Messages card shows it. A refusal, a person no channel reaches among them, goes back to the form in
 * the server's words, what was typed kept. A person known not to be allowed the press is answered as its
 * disabled control is, and nothing is sent.
 */
final readonly class SendAdminMessage
{
    /** What the page says once the message is sent. */
    public const string SENT = 'The message was kept, and sent where it could be.';

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  Whether the person is known not to be allowed the press.
     * @param  PersonPages  $pages  The Messages section of the person's page.
     * @param  UrlGenerator  $urls  The form's page.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private PersonPages $pages,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form, with `text` and the idempotency key.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): RedirectResponse
    {
        $backTo = $this->urls->route('admin.people.adminMessages.create', ['personId' => $personId, ...OpenedFrom::keptOrSent($request)]);
        if ($this->access->knownNotPermitted('sendAdminMessage')) {
            return $this->outcome->notPermitted($request, ShowSendAdminMessage::FORM, $backTo);
        }
        $sent = $this->api->sendAdminMessage($personId, new SendAdminMessageRequest(FormInput::text($request, 'text'), AdminMessageSentAs::tryFrom(FormInput::text($request, 'sentAs')) ?? AdminMessageSentAs::Organization), FormInput::text($request, IdempotencyKeys::FIELD));
        if ($sent instanceof Refusal) {
            return $this->outcome->refused($request, $sent, 'sendAdminMessage', ShowSendAdminMessage::FORM, $backTo);
        }

        return $this->outcome->done($request, $this->pages->messages($personId, OpenedFrom::keptOrSent($request)), self::SENT);
    }
}
