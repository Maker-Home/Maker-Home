<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\MembershipInvitation;

use App\ApiClient\MembershipInvitation;
use App\ApiClient\MembershipInvitationState;
use App\ApiClient\SinglePurposeLinkType;
use App\Services\Admin\OrganizationTime;
use App\Services\Links\LinkApi;
use App\Services\Links\LinkTokens;
use App\Support\Admin\FormFaults;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;

/**
 * `GET /membershipInvitation/{membershipInvitationId}`: the page an invitation's link opens (docs/design.md MEM-2,
 * D271). With the link's token it reads the invitation (`readMembershipInvitation`), and says who invited the
 * person to which plan, and that the adults on a plan see each other's payments, classes and visits. It asks
 * their date of birth, and offers Accept and Decline. After an answer it says what became of it, from what the
 * press left in this browser's session, since the link then no longer works. Where this browser holds no token
 * for the invitation, it says to open the link from the message again; one that no longer waits leads to the
 * page that says the invitation no longer works.
 */
final readonly class ShowMembershipInvitation
{
    /** The page's title. */
    public const string TITLE = 'Your invitation';

    /** The name of the page's form, for a refusal shown above it. */
    public const string FORM = 'membershipInvitation';

    /** Where the press keeps what became of the answer, for this page once the link no longer works. */
    public const string ANSWERED = 'membershipInvitation.answered';

    /**
     * @param  LinkApi  $links  The API with the link's token.
     * @param  LinkTokens  $tokens  The link's token.
     * @param  OrganizationTime  $organization  The organization's name.
     * @param  ClockInterface  $clock  Now.
     * @param  Session  $session  What the last press left.
     * @param  UrlGenerator  $urls  The page that says the invitation no longer works.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private LinkApi $links,
        private LinkTokens $tokens,
        private OrganizationTime $organization,
        private ClockInterface $clock,
        private Session $session,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  string  $membershipInvitationId  The invitation the link is for.
     */
    public function __invoke(string $membershipInvitationId): Response|RedirectResponse
    {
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

            return new RedirectResponse($this->urls->route('membershipInvitation.notWorking', [], false), 303);
        }

        return $this->page(['invitation' => $invitation, 'faults' => FormFaults::fromSession($this->session)]);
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
            'faults' => new FormFaults,
            'organizationName' => $this->organization->name(),
            ...$values,
        ])->render(), 200, ['Cache-Control' => 'no-store, private']);
    }
}
