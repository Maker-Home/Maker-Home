<?php

declare(strict_types=1);

namespace App\Contracts\Access;

use App\Contracts\Memberships\MembershipStandings;
use App\Services\Access\AccessDecision;
use App\Support\Access\PlanGrant;
use App\Support\Memberships\PersonStanding;

/**
 * What the access decision reads of a person's plans (docs/design.md MEM-3, ACC-16, ACC-2 step 4, P5, P6):
 * for each membership that covers the person at a moment, as holder or through a household they were in
 * that day, as {@see MembershipStandings::personAt()} answered it with its standing for them, and whose
 * standing is good or grace, what its plan on that day grants. Nothing the standing read is read again. It
 * answers in a fixed number of statements
 * however many memberships cover the person and however many areas their plans grant, and decides
 * nothing: whether any of it lets the person in is {@see AccessDecision}'s alone. It writes nothing, and
 * nothing it answers is kept. The memberships part implements it.
 */
interface AccessPlans
{
    /**
     * What each membership in good standing or grace that covers a person at a moment grants them.
     *
     * @param  PersonStanding  $standing  Where the person stands at the moment, as {@see MembershipStandings::personAt()} answered, with each membership that covers them.
     * @param  \DateTimeImmutable  $at  The moment it was answered for, which may be past or to come.
     * @return list<PlanGrant> In the order of the memberships' row keys; empty where none covers them in
     *                         good standing or grace.
     */
    public function grantsAt(PersonStanding $standing, \DateTimeImmutable $at): array;
}
