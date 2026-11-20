<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Contracts\Memberships\MembershipStandings;
use App\Enums\Access\AccessNotice;
use App\Enums\Access\AccessReason;
use App\Models\Memberships\GraceExtension;
use App\Models\Memberships\Membership;
use App\Services\Access\AccessDecision;
use App\Services\Memberships\GraceExtensionWriter;
use App\Services\Memberships\MembershipDays;
use App\Support\Access\AccessQuestion;
use App\Support\ActedBy;
use App\Support\Memberships\MembershipFacts;
use App\Support\Registrations\RegistrationSettings;
use Carbon\CarbonImmutable;

/**
 * Access follows standing through an admin's extension of grace (docs/design.md PAY-26, ACC-2, ACC-8,
 * MEM-6): a member in grace whose grace an admin extended is let in past the plan's grace, told that a
 * payment is overdue, through the extension's last day, and refused the day after. The one decider reads it through standing, and nothing of its own.
 */
final class GraceExtensionAccessTest extends AccessTestCase
{
    public function test_a_member_whose_grace_was_extended_is_let_in_to_its_day_and_refused_after(): void
    {
        $this->freezeTime();
        $person = $this->states->inGrace();
        $this->travel(-34)->days();
        $waiver = $this->waivers->waiver();
        $this->waivers->sign($waiver, $person);
        $this->travelBack();
        $this->freezeTime();
        $this->settings->set(RegistrationSettings::WAIVER_AGREEMENT, $waiver->public_id);
        $decision = $this->app->make(AccessDecision::class);
        $now = CarbonImmutable::now();
        $this->assertSame([AccessReason::MembershipLapsed], $decision->decide(new AccessQuestion($person, $now->addDays(15), true))->reasons, 'The plan\'s grace alone ends sooner.');
        $membership = $this->app->make(MembershipStandings::class)->personNow($person)->membership;
        $this->assertInstanceOf(Membership::class, $membership);
        $today = $this->app->make(MembershipDays::class)->today();

        $extended = $this->app->make(GraceExtensionWriter::class)->extend($membership, ActedBy::person($this->people->person()), MembershipFacts::addDays($today, 20), 'Will pay on Friday.');

        $this->assertInstanceOf(GraceExtension::class, $extended);
        $inGrace = $decision->decide(new AccessQuestion($person, $now->addDays(15), true));
        $this->assertTrue($inGrace->allowed);
        $this->assertSame(AccessNotice::PaymentOverdue, $inGrace->notice, 'The reader says a payment is overdue.');
        $this->assertTrue($decision->decide(new AccessQuestion($person, $now->addDays(20), true))->allowed);
        $this->assertSame([AccessReason::MembershipLapsed], $decision->decide(new AccessQuestion($person, $now->addDays(21), true))->reasons);
    }
}
