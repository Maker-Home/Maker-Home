<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\MembershipInvitation;

use App\ApiClient\MembershipInvitation;
use App\ApiClient\MembershipInvitationState;
use App\ApiClient\Money;
use App\ApiClient\OwnMembershipEnding;
use App\ApiClient\SinglePurposeLinkType;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\OrganizationTime;
use App\Services\Links\LinkApi;
use App\Services\Links\LinkTokens;
use App\Support\Admin\FormFaults;
use App\Support\Admin\MoneyWords;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;

/**
 * `GET /membership-invitation/{membershipInvitationId}`: the page an invitation's link opens (docs/design.md
 * MEM-2, D271). With the link's token it reads the invitation (`readMembershipInvitation`), and says who
 * invited the person to which plan, and that the adults on a plan see each other's payments, classes and
 * visits. Where the person pays for a membership of their own, it says, from the read alone, that accepting
 * ends it, how much of what is left of it goes back to the payment method that paid and how much is kept as
 * their credit; there is nothing to choose between the two. It asks their date of birth, and offers Accept and
 * Decline. After an answer it says what became of it, from what the press left in this browser's session,
 * since the link then no longer works. Where this browser holds no token for the invitation, it says to open
 * the link from the message again; one that no longer waits, or a press that found so, draws at this address
 * the page that says the invitation no longer works.
 */
final readonly class ShowMembershipInvitation
{
    /** The page's title. */
    public const string TITLE = 'Your invitation';

    /** The name of the page's form, for a refusal shown above it. */
    public const string FORM = 'membershipInvitation';

    /** What a press that found the invitation no longer works keeps for this page, which then says so. */
    public const string NOT_WORKING = 'membershipInvitation.notWorking';

    /** Where the press keeps what became of the answer, for this page once the link no longer works. */
    public const string ANSWERED = 'membershipInvitation.answered';

    /**
     * @param  LinkApi  $links  The API with the link's token.
     * @param  LinkTokens  $tokens  The link's token.
     * @param  OrganizationTime  $organization  The organization's name.
     * @param  ClockInterface  $clock  Now.
     * @param  Session  $session  What the last press left.
     * @param  AdminFeedback  $feedback  Whether the last press found the invitation no longer works.
     * @param  ShowMembershipInvitationNotWorking  $notWorking  The page that says the invitation no longer works, drawn at this address.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private LinkApi $links,
        private LinkTokens $tokens,
        private OrganizationTime $organization,
        private ClockInterface $clock,
        private Session $session,
        private AdminFeedback $feedback,
        private ShowMembershipInvitationNotWorking $notWorking,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  string  $membershipInvitationId  The invitation the link is for.
     */
    public function __invoke(string $membershipInvitationId): Response
    {
        if (($this->feedback->kept(self::NOT_WORKING)['id'] ?? null) === $membershipInvitationId) {
            return ($this->notWorking)();
        }
        $answered = $this->session->get(self::ANSWERED);
        if (is_array($answered) && ($answered['id'] ?? null) === $membershipInvitationId && is_string($answered['sentence'] ?? null)) {
            return $this->page(['answered' => $answered['sentence']]);
        }
        $token = $this->tokens->tokenFor($membershipInvitationId, SinglePurposeLinkType::MembershipInvitation->value, $this->clock->now()->getTimestamp());
        if ($token === null) {
            return $this->page(['hasToken' => false]);
        }
        $invitation = $this->links->client($token)->readMembershipInvitation($membershipInvitationId);
        if (! $invitation instanceof MembershipInvitation || $invitation->state !== MembershipInvitationState::Pending) {
            $this->tokens->forget($membershipInvitationId, SinglePurposeLinkType::MembershipInvitation->value);

            return ($this->notWorking)();
        }

        return $this->page(['invitation' => $invitation, 'faults' => FormFaults::fromSession($this->session)]);
    }

    /**
     * What accepting does to the membership of their own that the person pays for, as the read gives it, one
     * sentence each: that it ends, what goes back to the payment method, what is kept as their credit, or
     * that nothing is left of its present term.
     *
     * @param  OwnMembershipEnding  $own  The membership of their own, as the read gives it.
     * @return list<string>
     */
    public static function ownMembershipLines(OwnMembershipEnding $own): array
    {
        return ['Accepting ends your own '.$own->plan->name.' membership, and your place on this one starts today.', ...self::givenBackLines($own)];
    }

    /**
     * What ending the membership of their own gives back, as the read or the accept's answer gives it: what
     * goes back to the payment method that paid, what is kept as their credit, what goes back to another
     * person who paid part of the term, or that nothing is left.
     *
     * @param  OwnMembershipEnding  $own  The membership of their own.
     * @return list<string>
     */
    public static function givenBackLines(OwnMembershipEnding $own): array
    {
        if (MoneyWords::isNothing($own->unusedPart)) {
            return ['Nothing is left of its present term to give back.'];
        }
        $lines = [];
        if ($own->refundAmount->amount > 0) {
            $lines[] = MoneyWords::money($own->refundAmount).' goes back to the payment method that paid for it.';
        }
        if ($own->creditAmount->amount > 0) {
            $lines[] = MoneyWords::money($own->creditAmount).' can\'t go back to that payment method, so it is kept as your credit here. It shows on your Billing page.';
        }
        $toOthers = $own->unusedPart->amount - $own->refundAmount->amount - $own->creditAmount->amount;
        if ($toOthers > 0) {
            $lines[] = MoneyWords::money(new Money($toOthers, $own->unusedPart->currency)).' goes back to the person who paid for it.';
        }

        return $lines;
    }

    /**
     * The page, which keeps nothing and sends no referrer.
     *
     * @param  array<string, mixed>  $values  What the view draws.
     */
    private function page(array $values): Response
    {
        return new Response($this->views->make('public.membershipInvitation.show', [
            'hasToken' => true,
            'invitation' => null,
            'answered' => null,
            'faults' => FormFaults::fromSession($this->session),
            'organizationName' => $this->organization->name(),
            ...$values,
        ])->render(), 200, ['Cache-Control' => 'no-store, private']);
    }
}
