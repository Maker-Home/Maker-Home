<?php

declare(strict_types=1);

namespace Tests\Unit\Access;

use App\Enums\Access\AccessNotice;
use App\Enums\Access\AccessReason;
use App\Enums\Memberships\Standing;
use App\Models\People\Person;
use App\Services\Access\AccessDecision;
use App\Support\Access\AccessAnswer;
use App\Support\Access\AccessQuestion;
use PHPUnit\Framework\TestCase;
use Tests\Support\Access\ScriptedAccessCertifications;
use Tests\Support\Access\ScriptedAccessDoors;
use Tests\Support\Access\ScriptedAccessRegistrations;
use Tests\Support\Access\ScriptedStandings;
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
        $standings = new ScriptedStandings;

        $answer = (new AccessDecision($standings, new ScriptedAccessRegistrations, new ScriptedAccessDoors, new ScriptedAccessCertifications, ...(new ScriptedStepsFiveAndSix)->parts()))->decide(new AccessQuestion(null, new \DateTimeImmutable('@0'), true));

        $this->assertFalse($answer->allowed);
        $this->assertSame([AccessReason::CredentialUnknown], $answer->reasons);
        $this->assertSame([], $standings->askedAt);
    }

    public function test_a_credential_of_the_person_that_does_not_work_is_refused_for_its_own_reason_before_any_standing(): void
    {
        $standings = new ScriptedStandings;
        $standings->standing = Standing::Suspended;
        $decision = new AccessDecision($standings, new ScriptedAccessRegistrations, new ScriptedAccessDoors, new ScriptedAccessCertifications, ...(new ScriptedStepsFiveAndSix)->parts());

        foreach ([AccessReason::BadgeExpired, AccessReason::BadgeReplayed, AccessReason::EnrollmentRevoked] as $reason) {
            $answer = $decision->decide(new AccessQuestion(new Person, new \DateTimeImmutable('@0'), false, $reason));

            $this->assertSame([false, [$reason]], [$answer->allowed, $answer->reasons], $reason->value);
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
        $standings = new ScriptedStandings;
        $decision = new AccessDecision($standings, new ScriptedAccessRegistrations, new ScriptedAccessDoors, new ScriptedAccessCertifications, ...(new ScriptedStepsFiveAndSix)->parts());
        $expected = [
            [Standing::Good, true, [], null],
            [Standing::Grace, true, [], AccessNotice::PaymentOverdue],
            [Standing::Suspended, false, [AccessReason::Suspended], null],
            [Standing::Pending, false, [AccessReason::MembershipPending], null],
            [Standing::Lapsed, false, [AccessReason::MembershipLapsed], null],
            [Standing::Ended, false, [AccessReason::NoMembership], null],
            [null, false, [AccessReason::NoMembership], null],
        ];
        $this->assertCount(count(Standing::cases()) + 1, $expected, 'Every standing, and none, is answered.');

        foreach ($expected as [$standing, $allowed, $reasons, $notice]) {
            $standings->standing = $standing;

            $answer = $decision->decide(new AccessQuestion(new Person, new \DateTimeImmutable('@0'), true));

            $this->assertSame([$allowed, $reasons, $notice], [$answer->allowed, $answer->reasons, $answer->notice], 'For '.($standing->value ?? 'none').'.');
        }
    }

    public function test_a_place_out_of_service_refuses_after_a_suspension_and_before_the_membership_whose_reason_is_collected(): void
    {
        $standings = new ScriptedStandings;
        $decision = new AccessDecision($standings, new ScriptedAccessRegistrations, new ScriptedAccessDoors, new ScriptedAccessCertifications, ...(new ScriptedStepsFiveAndSix)->parts());
        $expected = [
            [Standing::Good, [AccessReason::OutOfService]],
            [Standing::Grace, [AccessReason::OutOfService]],
            [Standing::Suspended, [AccessReason::Suspended]],
            [Standing::Pending, [AccessReason::OutOfService, AccessReason::MembershipPending]],
            [Standing::Lapsed, [AccessReason::OutOfService, AccessReason::MembershipLapsed]],
            [Standing::Ended, [AccessReason::OutOfService, AccessReason::NoMembership]],
            [null, [AccessReason::OutOfService, AccessReason::NoMembership]],
        ];

        foreach ($expected as [$standing, $reasons]) {
            $standings->standing = $standing;

            $answer = $decision->decide(new AccessQuestion(new Person, new \DateTimeImmutable('@0'), false));

            $this->assertSame([false, $reasons], [$answer->allowed, $answer->reasons], 'For '.($standing->value ?? 'none').': out of service comes first, and the later reasons are collected after it.');
        }
        $this->assertSame([AccessReason::CredentialUnknown], $decision->decide(new AccessQuestion(null, new \DateTimeImmutable('@0'), false))->reasons, 'A code nobody holds is still unknown.');
    }

    public function test_a_tool_in_use_refuses_after_out_of_service_and_before_the_membership_whose_reason_is_collected(): void
    {
        $standings = new ScriptedStandings;
        $decision = new AccessDecision($standings, new ScriptedAccessRegistrations, new ScriptedAccessDoors, new ScriptedAccessCertifications, ...(new ScriptedStepsFiveAndSix)->parts());
        $at = new \DateTimeImmutable('@0');
        $expected = [
            [Standing::Good, true, [AccessReason::InUse]],
            [Standing::Good, false, [AccessReason::OutOfService, AccessReason::InUse]],
            [Standing::Lapsed, true, [AccessReason::InUse, AccessReason::MembershipLapsed]],
            [Standing::Lapsed, false, [AccessReason::OutOfService, AccessReason::InUse, AccessReason::MembershipLapsed]],
            [Standing::Suspended, true, [AccessReason::Suspended]],
        ];

        foreach ($expected as [$standing, $inService, $reasons]) {
            $standings->standing = $standing;

            $answer = $decision->decide(new AccessQuestion(new Person, $at, $inService, inUse: true));

            $this->assertSame([false, $reasons], [$answer->allowed, $answer->reasons], 'For '.($standing->value ?? 'none').': in use comes after out of service, and the later reasons are collected after it.');
        }
        $standings->standing = Standing::Good;
        $this->assertTrue($decision->decide(new AccessQuestion(new Person, $at, true, inUse: false))->allowed, 'A free tool lets in whom the rest lets in.');
        $this->assertSame([AccessReason::CredentialUnknown], $decision->decide(new AccessQuestion(null, $at, true, inUse: true))->reasons, 'A code nobody holds is still unknown.');
        $this->assertSame([AccessReason::BadgeExpired], $decision->decide(new AccessQuestion(new Person, $at, true, AccessReason::BadgeExpired, inUse: true))->reasons, 'A credential that does not work is refused for its own reason first.');
        $this->assertFalse(AccessReason::InUse->isOfCredential());
    }

    public function test_the_moment_asked_about_is_the_moment_standing_is_asked_at(): void
    {
        $standings = new ScriptedStandings;
        $standings->standing = Standing::Good;
        $past = new \DateTimeImmutable('@1000000');

        (new AccessDecision($standings, new ScriptedAccessRegistrations, new ScriptedAccessDoors, new ScriptedAccessCertifications, ...(new ScriptedStepsFiveAndSix)->parts()))->decide(new AccessQuestion(new Person, $past, true));

        $this->assertSame([$past], $standings->askedAt);
    }

    public function test_an_answer_keeps_its_facts_together(): void
    {
        $this->assertSame(AccessReason::None, AccessAnswer::allowed()->reason());
        $this->assertSame(AccessReason::Suspended, AccessAnswer::refused(AccessReason::Suspended, AccessReason::MembershipLapsed)->reason());
        $this->assertThrows(static fn (): AccessAnswer => new AccessAnswer(true, [AccessReason::Suspended], null), \InvalidArgumentException::class);
        $this->assertThrows(static fn (): AccessAnswer => new AccessAnswer(false, [], null), \InvalidArgumentException::class);
        $this->assertThrows(static fn (): AccessAnswer => new AccessAnswer(false, [AccessReason::None], null), \InvalidArgumentException::class);
        $this->assertThrows(static fn (): AccessAnswer => new AccessAnswer(false, [AccessReason::Suspended], AccessNotice::PaymentOverdue), \InvalidArgumentException::class);
        $this->assertThrows(static fn (): AccessAnswer => new AccessAnswer(false, [AccessReason::Suspended], null, registrationRefunded: true), \InvalidArgumentException::class);
        $this->assertThrows(static fn (): AccessAnswer => new AccessAnswer(false, [AccessReason::RegistrationCanceled], null, eventCanceled: true, registrationRefunded: true), \InvalidArgumentException::class);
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
