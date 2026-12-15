<?php

declare(strict_types=1);

namespace App\Listeners\Memberships;

use App\Contracts\Hooks\HookListener;
use App\Contracts\People\PersonRepository;
use App\Enums\Catalogue\HookName;
use App\Services\Memberships\FirstTermStarts;
use App\Services\Memberships\MembershipDays;
use App\Support\Hooks\HookAnnouncement;

/**
 * Starts the first terms that waited for a program its holder now completes (docs/design.md MEM-24): the
 * memberships part's listener for `certification.granted`. The grant is committed before it runs, in a worker,
 * as the system, so nothing it does can fail the grant. It asks for the person's memberships whose first term
 * waits for a program they now complete, counting every certification it grants, and starts each on the day of
 * the grant in the organization's days, not the day it runs ({@see FirstTermStarts::startCompleted()}). Running
 * it twice starts nothing twice; a start that is refused fails the job, so it is tried again.
 */
final readonly class StartFirstTermOnProgramCompleted implements HookListener
{
    /** The hook it listens on. */
    public const HookName HOOK = HookName::CertificationGranted;

    /**
     * @param  PersonRepository  $people  Finds the person.
     * @param  FirstTermStarts  $starts  Starts each term.
     * @param  MembershipDays  $days  The day of the grant.
     */
    public function __construct(
        private PersonRepository $people,
        private FirstTermStarts $starts,
        private MembershipDays $days,
    ) {}

    /**
     * Start the person's first terms that wait for a program they now complete.
     *
     * @param  HookAnnouncement  $hook  The hook: its `personId` is the person granted the certification.
     *
     * @throws \RuntimeException When a start was refused, so the job is tried again.
     */
    #[\Override]
    public function handle(HookAnnouncement $hook): void
    {
        $personId = $hook->ids['personId'] ?? null;
        $person = $personId === null ? null : $this->people->find($personId);
        if ($person === null) {
            return;
        }
        $this->starts->startCompleted($person, $this->days->dayOf($hook->happenedAt));
    }
}
