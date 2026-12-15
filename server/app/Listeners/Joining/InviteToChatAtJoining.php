<?php

declare(strict_types=1);

namespace App\Listeners\Joining;

use App\Contracts\Hooks\HookListener;
use App\Contracts\People\PersonRepository;
use App\Enums\Catalogue\HookName;
use App\Services\Joining\ChatInvitations;
use App\Support\Hooks\HookAnnouncement;

/**
 * Invites a new member to chat (docs/design.md SLK-3, P8): the joining part's listener for
 * `membership.joined`, which goes at joining, a first term that waits for a program included (MEM-24). Joining is committed before it runs, in a worker, as the system, so nothing it
 * does can fail the joining. It looks the person's chat account up by their email address, and where a
 * chat transport is in use and they still have none there, asks the membership role to invite them
 * ({@see ChatInvitations}). Any part that starts a person's membership is caught by announcing this hook
 * with that person's `personId`. Running it twice tells nobody twice. A transport at which the person
 * holds a match that could not be asked now, or a notice that could not be handed over now, fails the
 * job, so it is tried again.
 */
final readonly class InviteToChatAtJoining implements HookListener
{
    /** The hook it listens on. */
    public const HookName HOOK = HookName::MembershipJoined;

    /**
     * @param  PersonRepository  $people  Finds the person.
     * @param  ChatInvitations  $invitations  Looks their account up and asks the role.
     */
    public function __construct(
        private PersonRepository $people,
        private ChatInvitations $invitations,
    ) {}

    /**
     * Look the new member's chat accounts up, and ask the role to invite them where they have none.
     *
     * @param  HookAnnouncement  $hook  The hook: its `personId` is the person whose membership started.
     *
     * @throws \RuntimeException When the work could not all be done now, so the job is tried again.
     */
    #[\Override]
    public function handle(HookAnnouncement $hook): void
    {
        $personId = $hook->ids['personId'] ?? null;
        $person = $personId === null ? null : $this->people->find($personId);
        if ($person === null) {
            return;
        }
        if ($this->invitations->inviteAtJoining($person, $hook->hookId->value, $hook->causedByPersonId) === null) {
            throw new \RuntimeException('A new member\'s chat account could not be looked up, or an admin asked to invite them, now; the job is tried again.');
        }
    }
}
