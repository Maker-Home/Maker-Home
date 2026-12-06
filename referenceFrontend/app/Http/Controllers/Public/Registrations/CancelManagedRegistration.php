<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Registrations;

use App\ApiClient\SinglePurposeLinkType;
use App\Http\Controllers\Portal\Registrations\Cancellations;
use App\Services\Admin\FormOutcome;
use App\Services\Links\LinkApi;
use App\Services\Links\LinkTokens;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Psr\Clock\ClockInterface;

/**
 * `POST /registrations/{eventRegistrationId}/cancellation`: the press on the page the link that manages a
 * registration opens (docs/design.md EVT-7, SEC-32, `cancelEventRegistration`). With the link's token, and
 * the form's idempotency key so a second press cancels once, it cancels that one registration, and the
 * server gives back what the event's terms say. It goes back to the page, which says it is canceled and
 * what is given back; a refusal goes back there in the server's words. Later registrations that rest on
 * this one are canceled with it as the person's own page cancels them ({@see Cancellations}). Where the
 * browser holds no token for the registration, the page says to open the link again.
 */
final readonly class CancelManagedRegistration
{
    /**
     * @param  LinkApi  $links  The API with the link's token.
     * @param  LinkTokens  $tokens  The link's token.
     * @param  Cancellations  $cancellations  Cancels, with the link's token, and goes back to the page.
     * @param  ClockInterface  $clock  Now.
     * @param  FormOutcome  $outcome  Back to the page.
     * @param  UrlGenerator  $urls  The page.
     */
    public function __construct(
        private LinkApi $links,
        private LinkTokens $tokens,
        private Cancellations $cancellations,
        private ClockInterface $clock,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Cancel.
     *
     * @param  Request  $request  The form: its idempotency key.
     * @param  string  $eventRegistrationId  The registration the link is for.
     */
    public function __invoke(Request $request, string $eventRegistrationId): RedirectResponse
    {
        $page = $this->urls->route('registrationLinks.show', ['eventRegistrationId' => $eventRegistrationId], false);
        $token = $this->tokens->tokenFor($eventRegistrationId, SinglePurposeLinkType::ManageRegistration->value, $this->clock->now()->getTimestamp());
        if ($token === null) {
            return $this->outcome->to($page);
        }

        return $this->cancellations->cancel($request, $eventRegistrationId, ShowManagedRegistration::FORM, $page, $this->links->client($token));
    }
}
