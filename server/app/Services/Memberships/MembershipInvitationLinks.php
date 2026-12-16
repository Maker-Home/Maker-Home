<?php

declare(strict_types=1);

namespace App\Services\Memberships;

use App\Contracts\SignIn\SinglePurposeLinkRepository;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Models\Memberships\MembershipInvitation;
use App\Services\SignInPages\FrontendHome;
use App\Support\FrontendLinks;
use App\Support\FrontendPaths;
use App\Support\Refusal;
use App\Support\SignIn\LinkSubject;

/**
 * The single-purpose link of an invitation to take a place on a plan (docs/design.md MEM-2, D271, SEC-32): it
 * reads that one invitation and accepts or declines it. It goes to the address invited, never to a person on
 * record, so opening it proves the address and tells nobody whether that address is on file (SEC-16). It
 * works while the invitation waits for its answer and has not run out: after an answer, a cancel or its end
 * it is refused, so it serves its address once. It opens a page of the frontend with the secret in its query,
 * never its path (LOG-3), and opening it changes nothing. A link is made only in the worker that sends the
 * message it is in.
 */
final readonly class MembershipInvitationLinks
{
    /** The path of the frontend's page the link opens. */
    public const string PATH = FrontendPaths::MEMBERSHIP_INVITATION;

    /** The query's field that carries the link's secret. */
    public const string QUERY = 'link';

    /**
     * @param  SinglePurposeLinkRepository  $links  Issues the link.
     * @param  PlanPeopleReader  $reader  Whether an invitation still waits.
     * @param  FrontendHome  $frontendHome  The first-party frontend on file, whose origin a link is made from.
     */
    public function __construct(
        private SinglePurposeLinkRepository $links,
        private PlanPeopleReader $reader,
        private FrontendHome $frontendHome,
    ) {}

    /**
     * The address of the link of an invitation, made now; null where no first-party frontend is registered.
     *
     * @param  MembershipInvitation  $invitation  The invitation.
     */
    public function link(MembershipInvitation $invitation): ?string
    {
        $frontend = FrontendLinks::of($this->frontendHome);
        if (! $frontend->isSet()) {
            return null;
        }
        $secret = $this->links->issue(SinglePurposeLinkType::MembershipInvitation, $invitation->public_id);

        return $secret instanceof Refusal ? null : $frontend->to(self::PATH, [self::QUERY => $secret]);
    }

    /**
     * An invitation a link is issued for, with the address it goes to.
     *
     * @param  string  $invitationId  The invitation's public id.
     */
    public function subject(string $invitationId): ?LinkSubject
    {
        $invitation = MembershipInvitation::query()->where('public_id', $invitationId)->first();

        return $invitation === null ? null : new LinkSubject($invitation, null, $invitation->email);
    }

    /**
     * Whether the link of an invitation still works: it waits for its answer and has not run out.
     *
     * @param  string  $invitationId  The invitation's public id.
     */
    public function stands(string $invitationId): bool
    {
        $invitation = MembershipInvitation::query()->where('public_id', $invitationId)->first();

        return $invitation !== null && $this->reader->holdsPlace($invitation);
    }
}
