<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\NoShowAppeals;

use App\ApiClient\AppealNoShowRequest;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\SinglePurposeLinkType;
use App\Http\Controllers\Admin\NoShows\NoShowForms;
use App\Services\Admin\AdminFeedback;
use App\Services\Api\RefusalsForPeople;
use App\Services\Links\LinkApi;
use App\Services\Links\LinkTokens;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Psr\Clock\ClockInterface;

/**
 * `POST /noShowAppeals/{eventRegistrationId}`: Send appeal on the page a no-show's appeal link opens
 * (docs/design.md EVT-22, SEC-32, `appealNoShow`), with the link's token, the reason and the form's
 * idempotency key, so a second press appeals once. The appeal spends the link, so once it is sent the
 * token is forgotten and this browser's session keeps that it was sent, for the page. A refusal goes back
 * to the page in the server's words with the reason typed. A refusal after which the link does not work
 * leads to the page that says it can't be used any more: among them the 401 a second Send is answered
 * after the first one's answer was lost, since the first spent the link. Where this browser holds no token
 * for the registration, the page says the same.
 */
final readonly class SendNoShowAppealLink
{
    /** The refusals that end the link: spent, expired, revoked or never one, and the 401 of a token it no longer gives. */
    private const array SPENT = [RefusalCode::NoCredential, RefusalCode::LinkRefused, RefusalCode::LinkNotWorking, RefusalCode::NotFound, RefusalCode::PermissionMissing];

    /**
     * @param  LinkApi  $links  The API with the link's token.
     * @param  LinkTokens  $tokens  The link's token.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  AdminFeedback  $feedback  The refusal for the page.
     * @param  Session  $session  Where it is kept that the appeal was sent.
     * @param  ClockInterface  $clock  Now.
     * @param  UrlGenerator  $urls  The pages.
     */
    public function __construct(
        private LinkApi $links,
        private LinkTokens $tokens,
        private RefusalsForPeople $refusals,
        private AdminFeedback $feedback,
        private Session $session,
        private ClockInterface $clock,
        private UrlGenerator $urls,
    ) {}

    /**
     * Whether a refusal ends the link; any other, such as a server that is down or too many requests, is
     * drawn on the page in its words with the token kept.
     *
     * @param  Refusal  $refusal  The API's refusal.
     */
    public static function spent(Refusal $refusal): bool
    {
        return in_array(RefusalCode::tryFrom($refusal->error->code), self::SPENT, true);
    }

    /**
     * Send it.
     *
     * @param  Request  $request  The form: the reason and its idempotency key.
     * @param  string  $eventRegistrationId  The no-show's registration the link is for.
     */
    public function __invoke(Request $request, string $eventRegistrationId): RedirectResponse
    {
        $page = $this->urls->route('noShowAppealLinks.show', ['eventRegistrationId' => $eventRegistrationId], false);
        $type = SinglePurposeLinkType::NoShowAppeal->value;
        $token = $this->tokens->tokenFor($eventRegistrationId, $type, $this->clock->now()->getTimestamp());
        if ($token === null) {
            return new RedirectResponse($page, 303);
        }
        $reason = FormInput::text($request, 'reason');
        $appealed = $reason === ''
            ? NoShowForms::noReason()
            : $this->links->client($token)->appealNoShow($eventRegistrationId, new AppealNoShowRequest($reason), FormInput::text($request, IdempotencyKeys::FIELD));
        if ($appealed instanceof Refusal) {
            if (self::spent($appealed)) {
                $this->tokens->forget($eventRegistrationId, $type);

                return new RedirectResponse($this->urls->route('noShowAppealLinks.notWorking', [], false), 303);
            }
            $this->feedback->refused($this->refusals->forPerson($appealed, 'appealNoShow'), ShowNoShowAppealLink::FORM);
            $request->flashExcept(['_token']);

            return new RedirectResponse($page, 303);
        }
        $this->tokens->forget($eventRegistrationId, $type);
        $this->session->put(ShowNoShowAppealLink::SENT, $eventRegistrationId);

        return new RedirectResponse($page, 303);
    }
}
