<?php

declare(strict_types=1);

namespace Tests\Unit\Access;

use App\Enums\Access\AccessNotice;
use App\Enums\Access\AccessReason;
use App\Enums\Memberships\MembershipStatus;
use App\Models\People\Person;
use App\Services\Access\AccessDecision;
use App\Support\Access\AccessQuestion;
use App\Support\Access\AccessResult;
use PHPUnit\Framework\TestCase;
use Tests\Support\Access\ScriptedAccessCertifications;
use Tests\Support\Access\ScriptedAccessDoors;
use Tests\Support\Access\ScriptedAccessRegistrations;
use Tests\Support\Access\ScriptedStatuses;
use Tests\Support\Access\ScriptedStepsFiveAndSix;

/**
 * The one decider (docs/design.md ACC-1, ACC-2, ACC-3, MEM-6, PAY-23): nobody is refused as unknown and
 * no standing is asked; good standing allows; grace allows with the notice that the payment is overdue;
 * suspended, pending and lapsed each refuse with their own reason; none and ended refuse as no
 * membership; and the moment asked about is the moment standing is asked at.
 */
final class AccessDecisionTest extends TestCase
{
    public function test_a_credential_of_nobody_is_refused_as_unknown_with_no_standing_asked(): void
    {
        $standings = new ScriptedStatuses;

        $result = (new AccessDecision($standings, new ScriptedAccessRegistrations, new ScriptedAccessDoors, new ScriptedAccessCertifications, ...(new ScriptedStepsFiveAndSix)->parts()))->decide(new AccessQuestion(null, new \DateTimeImmutable('@0'), true));

        $this->assertFalse($result->allowed);
        $this->assertSame([AccessReason::CredentialUnknown], $result->reasons);
        $this->assertSame([], $standings->askedAt);
    }

    public function test_a_credential_of_the_person_that_does_not_work_is_refused_for_its_own_reason_before_any_standing(): void
    {
        $standings = new ScriptedStatuses;
        $standings->standing = MembershipStatus::Suspended;
        $decision = new AccessDecision($standings, new ScriptedAccessRegistrations, new ScriptedAccessDoors, new ScriptedAccessCertifications, ...(new ScriptedStepsFiveAndSix)->parts());

        foreach ([AccessReason::BadgeExpired, AccessReason::BadgeReplayed, AccessReason::EnrollmentRevoked] as $reason) {
            $result = $decision->decide(new AccessQuestion(new Person, new \DateTimeImmutable('@0'), false, $reason));

            $this->assertSame([false, [$reason]], [$result->allowed, $result->reasons], $reason->value);
        }
        $this->assertSame([], $standings->askedAt, 'The first step answers it, and no standing is asked.');
    }

    public function test_only_a_reason_of_a_credential_is_asked_as_one(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new AccessQuestion(new Person, new \DateTimeImmutable('@0'), true, AccessReason::Suspended);
    }

    public function test_each_standing_is_answered_with_its_reason_or_notice(): void
    {
        $standings = new ScriptedStatuses;
        $decision = new AccessDecision($standings, new ScriptedAccessRegistrations, new ScriptedAccessDoors, new ScriptedAccessCertifications, ...(new ScriptedStepsFiveAndSix)->parts());
        $expected = [
            [MembershipStatus::Good, true, [], null],
            [MembershipStatus::Grace, true, [], AccessNotice::PaymentOverdue],
            [MembershipStatus::Suspended, false, [AccessReason::Suspended], null],
            [MembershipStatus::Pending, false, [AccessReason::MembershipPending], null],
            [MembershipStatus::Lapsed, false, [AccessReason::MembershipLapsed], null],
            [MembershipStatus::Ended, false, [AccessReason::NoMembership], null],
            [null, false, [AccessReason::NoMembership], null],
        ];
        $this->assertCount(count(MembershipStatus::cases()) + 1, $expected, 'Every standing, and none, is answered.');

        foreach ($expected as [$standing, $allowed, $reasons, $notice]) {
            $standings->standing = $standing;

            $result = $decision->decide(new AccessQuestion(new Person, new \DateTimeImmutable('@0'), true));

            $this->assertSame([$allowed, $reasons, $notice], [$result->allowed, $result->reasons, $result->notice], 'For '.($standing->value ?? 'none').'.');
        }
    }

    public function test_a_place_out_of_service_refuses_after_a_suspension_and_before_the_membership_whose_reason_is_collected(): void
    {
        $standings = new ScriptedStatuses;
        $decision = new AccessDecision($standings, new ScriptedAccessRegistrations, new ScriptedAccessDoors, new ScriptedAccessCertifications, ...(new ScriptedStepsFiveAndSix)->parts());
        $expected = [
            [MembershipStatus::Good, [AccessReason::OutOfService]],
            [MembershipStatus::Grace, [AccessReason::OutOfService]],
            [MembershipStatus::Suspended, [AccessReason::Suspended]],
            [MembershipStatus::Pending, [AccessReason::OutOfService, AccessReason::MembershipPending]],
            [MembershipStatus::Lapsed, [AccessReason::OutOfService, AccessReason::MembershipLapsed]],
            [MembershipStatus::Ended, [AccessReason::OutOfService, AccessReason::NoMembership]],
            [null, [AccessReason::OutOfService, AccessReason::NoMembership]],
        ];

        foreach ($expected as [$standing, $reasons]) {
            $standings->standing = $standing;

            $result = $decision->decide(new AccessQuestion(new Person, new \DateTimeImmutable('@0'), false));

            $this->assertSame([false, $reasons], [$result->allowed, $result->reasons], 'For '.($standing->value ?? 'none').': out of service comes first, and the later reasons are collected after it.');
        }
        $this->assertSame([AccessReason::CredentialUnknown], $decision->decide(new AccessQuestion(null, new \DateTimeImmutable('@0'), false))->reasons, 'A code nobody holds is still unknown.');
    }

    public function test_a_tool_in_use_refuses_after_out_of_service_and_before_the_membership_whose_reason_is_collected(): void
    {
        $standings = new ScriptedStatuses;
        $decision = new AccessDecision($standings, new ScriptedAccessRegistrations, new ScriptedAccessDoors, new ScriptedAccessCertifications, ...(new ScriptedStepsFiveAndSix)->parts());
        $at = new \DateTimeImmutable('@0');
        $expected = [
            [MembershipStatus::Good, true, [AccessReason::InUse]],
            [MembershipStatus::Good, false, [AccessReason::OutOfService, AccessReason::InUse]],
            [MembershipStatus::Lapsed, true, [AccessReason::InUse, AccessReason::MembershipLapsed]],
            [MembershipStatus::Lapsed, false, [AccessReason::OutOfService, AccessReason::InUse, AccessReason::MembershipLapsed]],
            [MembershipStatus::Suspended, true, [AccessReason::Suspended]],
        ];

        foreach ($expected as [$standing, $inService, $reasons]) {
            $standings->standing = $standing;

            $result = $decision->decide(new AccessQuestion(new Person, $at, $inService, inUse: true));

            $this->assertSame([false, $reasons], [$result->allowed, $result->reasons], 'For '.($standing->value ?? 'none').': in use comes after out of service, and the later reasons are collected after it.');
        }
        $standings->standing = MembershipStatus::Good;
        $this->assertTrue($decision->decide(new AccessQuestion(new Person, $at, true, inUse: false))->allowed, 'A free tool lets in whom the rest lets in.');
        $this->assertSame([AccessReason::CredentialUnknown], $decision->decide(new AccessQuestion(null, $at, true, inUse: true))->reasons, 'A code nobody holds is still unknown.');
        $this->assertSame([AccessReason::BadgeExpired], $decision->decide(new AccessQuestion(new Person, $at, true, AccessReason::BadgeExpired, inUse: true))->reasons, 'A credential that does not work is refused for its own reason first.');
        $this->assertFalse(AccessReason::InUse->isOfCredential());
    }

    public function test_the_moment_asked_about_is_the_moment_standing_is_asked_at(): void
    {
        $standings = new ScriptedStatuses;
        $standings->standing = MembershipStatus::Good;
        $past = new \DateTimeImmutable('@1000000');

        (new AccessDecision($standings, new ScriptedAccessRegistrations, new ScriptedAccessDoors, new ScriptedAccessCertifications, ...(new ScriptedStepsFiveAndSix)->parts()))->decide(new AccessQuestion(new Person, $past, true));

        $this->assertSame([$past], $standings->askedAt);
    }

    public function test_an_answer_keeps_its_facts_together(): void
    {
        $this->assertSame(AccessReason::None, AccessResult::allowed()->reason());
        $this->assertSame(AccessReason::Suspended, AccessResult::refused(AccessReason::Suspended, AccessReason::MembershipLapsed)->reason());
        $this->assertThrows(static fn (): AccessResult => new AccessResult(true, [AccessReason::Suspended], null), \InvalidArgumentException::class);
        $this->assertThrows(static fn (): AccessResult => new AccessResult(false, [], null), \InvalidArgumentException::class);
        $this->assertThrows(static fn (): AccessResult => new AccessResult(false, [AccessReason::None], null), \InvalidArgumentException::class);
        $this->assertThrows(static fn (): AccessResult => new AccessResult(false, [AccessReason::Suspended], AccessNotice::PaymentOverdue), \InvalidArgumentException::class);
        $this->assertThrows(static fn (): AccessResult => new AccessResult(false, [AccessReason::Suspended], null, registrationRefunded: true), \InvalidArgumentException::class);
        $this->assertThrows(static fn (): AccessResult => new AccessResult(false, [AccessReason::RegistrationCanceled], null, sessionCanceled: true, registrationRefunded: true), \InvalidArgumentException::class);
    }

    /**
     * Assert that some work throws.
     *
     * @param  \Closure(): mixed  $work  The work.
     * @param  class-string<\Throwable>  $class  What it throws.
     */
    private function assertThrows(\Closure $work, string $class): void
    {
        try {
            $work();
        } catch (\Throwable $thrown) {
            $this->assertInstanceOf($class, $thrown);

            return;
        }
        $this->fail("Nothing was thrown, where {$class} was expected.");
    }
}
