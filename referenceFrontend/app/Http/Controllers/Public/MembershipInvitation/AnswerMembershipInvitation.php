<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\MembershipInvitation;

use App\ApiClient\MembershipInvitation;
use App\ApiClient\MembershipInvitationResponse;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\SetMembershipInvitationResponseRequest;
use App\ApiClient\SinglePurposeLinkType;
use App\Services\Admin\AdminFeedback;
use App\Services\Api\RefusalsForPeople;
use App\Services\Links\LinkApi;
use App\Services\Links\LinkTokens;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Psr\Clock\ClockInterface;

/**
 * `POST /membershipInvitation/{membershipInvitationId}/response`: Accept or Decline on the invitation's page
 * (docs/design.md MEM-2, D271, `setMembershipInvitationResponse`), with the date of birth typed to accept. With the
 * link's token it first reads the invitation, for who invited them to which plan, then answers it. The answer is
 * kept in this browser's session for the invitation's page, since the link no longer works after it, and the
 * link's token is forgotten. A refusal goes back to the page in plain words with the date typed; one after which
 * the link does not work leads to the page that says so. Where the browser holds no token for the invitation,
 * the page says to open the link again.
 */
final readonly class AnswerMembershipInvitation
{
    /** The refusals after which the link does not work. */
    private const array NOT_WORKING = [RefusalCode::NoCredential, RefusalCode::LinkRefused, RefusalCode::NotFound];

    /**
     * @param  LinkApi  $links  The API with the link's token.
     * @param  LinkTokens  $tokens  The link's token.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  AdminFeedback  $feedback  The refusal for the page.
     * @param  Session  $session  Where what became of the answer is kept.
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
     * Answer it.
     *
     * @param  Request  $request  The form: Accept or Decline, and the date of birth.
     * @param  string  $membershipInvitationId  The invitation the link is for.
     */
    public function __invoke(Request $request, string $membershipInvitationId): RedirectResponse
    {
        $page = $this->urls->route('membershipInvitation.show', ['membershipInvitationId' => $membershipInvitationId], false);
        $type = SinglePurposeLinkType::MembershipInvitation->value;
        $token = $this->tokens->tokenFor($membershipInvitationId, $type, $this->clock->now()->getTimestamp());
        if ($token === null) {
            return new RedirectResponse($page, 303);
        }
        $api = $this->links->client($token);
        $invitation = $api->readMembershipInvitation($membershipInvitationId);
        $accept = $request->input('response') === MembershipInvitationResponse::Accepted->value;
        $born = trim((string) $request->string('dateOfBirth'));
        $answered = $invitation instanceof MembershipInvitation
            ? $api->setMembershipInvitationResponse($membershipInvitationId, new SetMembershipInvitationResponseRequest(
                $accept ? MembershipInvitationResponse::Accepted : MembershipInvitationResponse::Declined,
                $accept ? ($born === '' ? null : $born) : Omitted::Field,
            ))
            : $invitation;
        if ($answered instanceof Refusal) {
            if (in_array(RefusalCode::tryFrom($answered->error->code), self::NOT_WORKING, true)) {
                $this->tokens->forget($membershipInvitationId, $type);

                return new RedirectResponse($this->urls->route('membershipInvitation.notWorking', [], false), 303);
            }
            $this->feedback->refused($this->refusals->forPerson($answered, 'setMembershipInvitationResponse'), ShowMembershipInvitation::FORM);
            $request->flashExcept(['_token']);

            return new RedirectResponse($page, 303);
        }
        $this->tokens->forget($membershipInvitationId, $type);
        $payer = $invitation->payer->name ?? 'The person who invited you';
        $plan = $invitation->plan->name;
        $this->session->put(ShowMembershipInvitation::ANSWERED, ['id' => $membershipInvitationId, 'sentence' => $accept
            ? 'You are now on '.$payer.'\'s '.$plan.' membership. If you do not sign in here yet, a link to set up your sign-in is on its way to your email.'
            : 'You declined the invitation. '.$payer.' has been told.']);

        return new RedirectResponse($page, 303);
    }
}
