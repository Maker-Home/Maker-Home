<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\MembershipInvitation;

use App\ApiClient\AcceptMembershipInvitationRequest;
use App\ApiClient\AcceptMembershipInvitationRequestRefundAmount;
use App\ApiClient\MembershipInvitation;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\SinglePurposeLinkType;
use App\Services\Admin\AdminFeedback;
use App\Services\Api\RefusalsForPeople;
use App\Services\Links\LinkApi;
use App\Services\Links\LinkTokens;
use App\Support\Admin\FormInput;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Psr\Clock\ClockInterface;

/**
 * `POST /membershipInvitation/{membershipInvitationId}/response`: Accept or Decline on the invitation's page
 * (docs/design.md MEM-2, D271): Accept sends `acceptMembershipInvitation` with the date of birth typed, and,
 * where the page said a membership of the person's own ends, the refund the page showed, sent as it is: the server
 * refunds that or refuses it with the refund it would make now, and the page is drawn again from a fresh read with
 * those words at its top. Decline sends `declineMembershipInvitation`, with nothing. With the link's token it first reads the invitation, for who invited them to which
 * plan, then answers it. The answer is
 * kept in this browser's session for the invitation's page, since the link no longer works after it, and the
 * link's token is forgotten. A refusal goes back to the page in plain words with the date typed; one after which
 * the link does not work leads to the page that says so. Where the browser holds no token for the invitation,
 * the page says to open the link again.
 * The press goes with the version tag of the record the form was drawn from ({@see RecordTags}), and a
 * change made since is refused in the server's words.
 */
final readonly class AnswerMembershipInvitation
{
    /** The refusals after which the link does not work. */
    private const array NOT_WORKING = [RefusalCode::NoCredential, RefusalCode::LinkRefused, RefusalCode::NotFound, RefusalCode::PermissionMissing];

    /** The value of the Accept button; any other press declines. */
    public const string ACCEPT = 'accepted';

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
        // The answer goes with the version tag of the invitation as the page showed it, never this read's,
        // which is for the words said after; a form without it is drawn again, and nothing is sent.
        $accept = $request->input('response') === self::ACCEPT;
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            $this->feedback->refused($this->refusals->untagged($accept ? 'acceptMembershipInvitation' : 'declineMembershipInvitation'), ShowMembershipInvitation::FORM);
            $request->flashExcept(['_token']);

            return new RedirectResponse($page, 303);
        }
        $api = $this->links->client($token);
        $invitation = $api->readMembershipInvitation($membershipInvitationId);
        $born = trim((string) $request->string('dateOfBirth'));
        $answered = match (true) {
            ! $invitation instanceof MembershipInvitation => $invitation,
            $accept => $api->acceptMembershipInvitation($membershipInvitationId, new AcceptMembershipInvitationRequest($born === '' ? null : $born, self::refundShown($request)), $etag),
            default => $api->declineMembershipInvitation($membershipInvitationId, $etag),
        };
        if ($answered instanceof Refusal) {
            if (in_array(RefusalCode::tryFrom($answered->error->code), self::NOT_WORKING, true)) {
                $this->tokens->forget($membershipInvitationId, $type);

                return new RedirectResponse($this->urls->route('membershipInvitation.notWorking', [], false), 303);
            }
            $this->feedback->refused($this->refusals->forPerson($answered, $accept ? 'acceptMembershipInvitation' : 'declineMembershipInvitation'), ShowMembershipInvitation::FORM);
            $request->flashExcept(['_token']);

            return new RedirectResponse($page, 303);
        }
        $this->tokens->forget($membershipInvitationId, $type);
        $payer = $invitation->payer->name ?? 'The person who invited you';
        $plan = $invitation->plan->name;
        $own = $answered->ownMembership;
        $ended = $own === null ? '' : ' Your own '.$own->plan->name.' membership has ended. '.implode(' ', ShowMembershipInvitation::givenBackLines($own));
        $this->session->put(ShowMembershipInvitation::ANSWERED, ['id' => $membershipInvitationId, 'sentence' => $accept
            ? 'You are now on '.$payer.'\'s '.$plan.' membership.'.rtrim($ended).' If you do not sign in here yet, a link to set up your sign-in is on its way to your email.'
            : 'You declined the invitation. '.$payer.' has been told.']);

        return new RedirectResponse($page, 303);
    }

    /**
     * The refund the page showed of the person's own membership, as the form carries it; omitted where the
     * form carries none, as for a person who pays for no membership of their own.
     *
     * @param  Request  $request  The form.
     */
    private static function refundShown(Request $request): AcceptMembershipInvitationRequestRefundAmount|Omitted
    {
        $amount = FormInput::wholeNumberOf(FormInput::text($request, 'refundAmount'));
        $currency = FormInput::text($request, 'refundCurrency');

        return $amount === null || $currency === '' ? Omitted::Field : new AcceptMembershipInvitationRequestRefundAmount($amount, $currency);
    }
}
