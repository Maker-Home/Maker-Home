<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Registrations;

use App\ApiClient\Refusal;
use App\ApiClient\SendRegistrationMessageRequest;
use App\ApiClient\SinglePurposeLinkType;
use App\Services\Admin\FormOutcome;
use App\Services\Links\LinkApi;
use App\Services\Links\LinkTokens;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Psr\Clock\ClockInterface;

/**
 * `POST /registrations/{eventRegistrationId}/messages`: Send, in the messages of the page the link that manages
 * a registration opens (docs/design.md EVT-46, SEC-32, `sendRegistrationMessage`). With the link's token, and
 * the form's idempotency key so a second press sends once, it writes to the class's instructors as the
 * registration's person. It goes back to the page, redrawing the messages in place, which then show it; a
 * refusal goes back there in the server's words, what was typed kept. Where the browser holds no token for the
 * registration, the page says to open the link again.
 */
final readonly class SendManagedRegistrationMessage
{
    /** What the page says once the message is sent. */
    public const string SENT = 'Your message was sent.';

    /**
     * @param  LinkApi  $links  The API with the link's token.
     * @param  LinkTokens  $tokens  The link's token.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     * @param  ClockInterface  $clock  Now.
     * @param  UrlGenerator  $urls  The page.
     */
    public function __construct(
        private LinkApi $links,
        private LinkTokens $tokens,
        private FormOutcome $outcome,
        private ClockInterface $clock,
        private UrlGenerator $urls,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form: the words and its idempotency key.
     * @param  string  $eventRegistrationId  The registration the link is for.
     */
    public function __invoke(Request $request, string $eventRegistrationId): RedirectResponse
    {
        $page = $this->urls->route('registrationLinks.show', ['eventRegistrationId' => $eventRegistrationId], false);
        $token = $this->tokens->tokenFor($eventRegistrationId, SinglePurposeLinkType::ManageRegistration->value, $this->clock->now()->getTimestamp());
        if ($token === null) {
            return $this->outcome->to($page);
        }
        $sent = $this->links->client($token)->sendRegistrationMessage($eventRegistrationId, new SendRegistrationMessageRequest(FormInput::text($request, 'text')), FormInput::text($request, IdempotencyKeys::FIELD));
        if ($sent instanceof Refusal) {
            return $this->outcome->refused($request, $sent, 'sendRegistrationMessage', ShowManagedRegistration::MESSAGE_FORM, $page);
        }

        return $this->outcome->done($request, $page, self::SENT);
    }
}
