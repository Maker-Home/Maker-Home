<?php

declare(strict_types=1);

namespace Tests\Unit\Access;

use App\Enums\Access\AccessCredentialType;
use App\Enums\Access\AccessNotice;
use App\Enums\Access\AccessReason;
use App\Enums\Certifications\CertificationState;
use App\Enums\Memberships\MembershipStatus;
use App\Enums\Sessions\RegistrationState;
use App\Models\Areas\Area;
use App\Models\Certifications\Certification;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Models\Tools\Tool;
use App\Services\Access\AccessDecision;
use App\Support\Access\AccessLines;
use App\Support\Access\AccessQuestion;
use App\Support\Access\AccessResult;
use App\Support\Access\AccessWords;
use App\Support\Access\AreaCertifications;
use App\Support\Access\CertificationShortfall;
use App\Support\Access\PlaceCertifications;
use App\Support\Access\RegistrationAccess;
use App\Support\Areas\AreaChain;
use App\Support\Sessions\SessionAccess;
use App\Support\Sessions\TimeSpan;
use Database\Fixtures\Samples\CertificationSamples;
use PHPUnit\Framework\TestCase;
use Tests\Support\Access\ScriptedAccessCertifications;
use Tests\Support\Access\ScriptedAccessDoors;
use Tests\Support\Access\ScriptedAccessRegistrations;
use Tests\Support\Access\ScriptedStatuses;
use Tests\Support\Access\ScriptedStepsFiveAndSix;

/**
 * The decider's certification step (docs/design.md ACC-2 step 7, ACC-3, CERT-2, CERT-6, EVT-36, MEM-5):
 * a tool's own certifications and every one an area on the way marks as required, each held current or
 * due; at an area on the way that marks none, one of those attached inside it; current and due count,
 * expired, lapsed, revoked and none do not; the reasons and their order; the reader's two lines; a due
 * one's notice; every reason collected after the membership's; and a registration that holds there, or a
 * session pass, passes the step.
 */
final class CertificationDecisionTest extends TestCase
{
    private ScriptedStatuses $statuses;

    private ScriptedAccessRegistrations $registrations;

    private ScriptedAccessCertifications $certifications;

    private AccessDecision $decision;

    private \DateTimeImmutable $at;

    private Area $building;

    private Area $shop;

    private Tool $saw;

    private Certification $orientation;

    private Certification $sawCertification;

    private Certification $shopSafety;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->at = new \DateTimeImmutable('@2000000000');
        $this->statuses = new ScriptedStatuses;
        $this->statuses->standing = MembershipStatus::Good;
        $this->registrations = new ScriptedAccessRegistrations;
        $this->certifications = new ScriptedAccessCertifications;
        $this->decision = new AccessDecision($this->statuses, $this->registrations, new ScriptedAccessDoors, $this->certifications, ...(new ScriptedStepsFiveAndSix)->parts());
        $this->building = $this->area(1, 'Main building');
        $this->shop = $this->area(2, 'The wood shop at the back');
        $this->saw = new Tool;
        $this->saw->id = 11;
        $this->orientation = $this->certification(1, 'Orientation', 'New member orientation', null);
        $this->sawCertification = $this->certification(2, CertificationSamples::CERTIFICATIONS['tableSaw'][0], 'Saw 101', 'Saw again');
        $this->shopSafety = $this->certification(3, CertificationSamples::CERTIFICATIONS['woodSafety'][0], null, null);
    }

    public function test_a_tool_asks_for_what_it_lists_and_each_state_counts_as_the_table_says(): void
    {
        $this->certifications->asked = new PlaceCertifications([$this->sawCertification], [$this->level($this->shop, [], [2])]);
        $expected = [
            [null, false, [AccessReason::CertificationMissing], null, ['Not certified', 'Take Saw 101']],
            [CertificationState::Current, true, [], null, ['Sam Rivera', 'Go ahead']],
            [CertificationState::DueForRenewal, true, [], AccessNotice::CertificationExpiresSoon, ['Sam Rivera', 'Cert expires soon']],
            [CertificationState::Expired, false, [AccessReason::CertificationExpired], null, ['Cert expired', 'Take Saw again']],
            [CertificationState::Lapsed, false, [AccessReason::CertificationMissing], null, ['Not certified', 'Take Saw 101']],
            [CertificationState::Revoked, false, [AccessReason::CertificationMissing], null, ['Not certified', 'Take Saw 101']],
        ];

        foreach ($expected as [$state, $allowed, $reasons, $notice, $lines]) {
            $this->certifications->statuses = $state === null ? [] : [2 => $state];

            $result = $this->badge($this->saw);

            $label = $state->value ?? 'none';
            $this->assertSame([$allowed, $reasons, $notice], [$result->allowed, $result->reasons, $result->notice], $label);
            $this->assertSame($lines, self::lines(AccessWords::of($result, 'Sam Rivera')), $label);
            $this->assertSame($reasons === [] ? [] : [$this->sawCertification], array_map(static fn (CertificationShortfall $shortfall): ?Certification => $shortfall->certification, $result->shortfalls), "{$label}: what lacks is the tool's own, and no area's adds to it.");
        }
    }

    public function test_a_required_one_lets_in_and_refuses_as_each_state_counts_and_only_its_first_line_names_it(): void
    {
        $this->certifications->asked = new PlaceCertifications([], [$this->level($this->building, [$this->sawCertification], [2])]);
        // The same people are let in and refused, for the same reasons, as before the required one was named.
        $expected = [
            [null, false, [AccessReason::CertificationMissing], [CertificationSamples::CERTIFICATIONS['tableSaw'][0].' needed', 'Take Saw 101']],
            [CertificationState::Current, true, [], ['Sam Rivera', 'Go ahead']],
            [CertificationState::DueForRenewal, true, [], ['Sam Rivera', 'Cert expires soon']],
            [CertificationState::Expired, false, [AccessReason::CertificationExpired], ['Cert expired', 'Take Saw again']],
            [CertificationState::Lapsed, false, [AccessReason::CertificationMissing], [CertificationSamples::CERTIFICATIONS['tableSaw'][0].' needed', 'Take Saw 101']],
            [CertificationState::Revoked, false, [AccessReason::CertificationMissing], [CertificationSamples::CERTIFICATIONS['tableSaw'][0].' needed', 'Take Saw 101']],
        ];

        foreach ($expected as [$state, $allowed, $reasons, $lines]) {
            $this->certifications->statuses = $state === null ? [] : [2 => $state];

            $result = $this->badge($this->building);

            $label = $state->value ?? 'none';
            $this->assertSame([$allowed, $reasons], [$result->allowed, $result->reasons], $label);
            $this->assertSame($lines, self::lines(AccessWords::of($result, 'Sam Rivera')), $label);
        }
    }

    public function test_a_required_one_comes_first_the_top_first_and_holds_whatever_else_is_held(): void
    {
        $this->certifications->asked = new PlaceCertifications([$this->sawCertification], [$this->level($this->building, [$this->orientation], [1, 2, 3]), $this->level($this->shop, [], [2, 3])]);
        $this->certifications->statuses = [2 => CertificationState::Current, 3 => CertificationState::Current];

        $result = $this->badge($this->saw);

        $this->assertSame([AccessReason::CertificationMissing], $result->reasons, 'The required one, whatever else is held (MEM-5).');
        $this->assertSame($this->building, $result->shortfalls[0]->area);
        $this->assertSame(['Orientation needed', 'Orientation'], self::lines(AccessWords::of($result, '')), 'The required one by its name; take and the program would not fit, so the name.');

        $this->certifications->statuses = [];
        $this->assertSame([$this->orientation, $this->sawCertification], array_map(static fn (CertificationShortfall $shortfall): ?Certification => $shortfall->certification, $this->badge($this->saw)->shortfalls), 'The required one, then the tool\'s own.');

        $this->certifications->statuses = [1 => CertificationState::Current, 2 => CertificationState::Current];
        $this->assertTrue($this->badge($this->saw)->allowed);
    }

    public function test_an_area_that_marks_none_lets_in_a_holder_of_any_one_attached_inside_it(): void
    {
        $this->certifications->asked = new PlaceCertifications([], [$this->level($this->shop, [], [2, 3], [$this->sawCertification, $this->shopSafety])]);

        $result = $this->badge($this->shop);

        $this->assertSame([AccessReason::CertificationMissing], $result->reasons);
        $this->assertSame([null, $this->shop, [$this->sawCertification, $this->shopSafety]], [$result->shortfalls[0]->certification, $result->shortfalls[0]->area, $result->shortfalls[0]->choices]);
        $this->assertSame(['Not certified', 'The wood shop at the'], self::lines(AccessWords::of($result, '')), 'The area\'s name, cut to fit.');

        foreach ([2, 3] as $key) {
            $this->certifications->statuses = [$key => CertificationState::Current];
            $this->assertSame([true, null], [$this->badge($this->shop)->allowed, $this->badge($this->shop)->notice], "One attached inside, {$key}, lets the holder in.");
        }
        $this->certifications->statuses = [3 => CertificationState::DueForRenewal];
        $this->assertSame(AccessNotice::CertificationExpiresSoon, $this->badge($this->shop)->notice, 'Held only due, it says so.');
        $this->certifications->statuses = [3 => CertificationState::Expired];
        $this->assertFalse($this->badge($this->shop)->allowed, 'An expired one does not count.');

        $this->certifications->asked = new PlaceCertifications([], [$this->level($this->shop, [], [])]);
        $this->certifications->statuses = [];
        $this->assertTrue($this->badge($this->shop)->allowed, 'An area with nothing attached inside asks nothing.');
    }

    public function test_every_reason_is_collected_after_the_membership_and_the_first_is_unchanged(): void
    {
        $this->certifications->asked = new PlaceCertifications([$this->sawCertification], []);
        $this->statuses->standing = MembershipStatus::Lapsed;

        $this->assertSame([AccessReason::MembershipLapsed, AccessReason::CertificationMissing], $this->badge($this->saw)->reasons);
        $this->assertSame([AccessReason::OutOfService, AccessReason::MembershipLapsed, AccessReason::CertificationMissing], $this->decision->decide(new AccessQuestion(new Person, $this->at, false, null, AccessCredentialType::Badge, 3, $this->saw))->reasons);

        $this->statuses->standing = MembershipStatus::Grace;
        $this->certifications->statuses = [2 => CertificationState::DueForRenewal];
        $this->assertSame(AccessNotice::PaymentOverdue, $this->badge($this->saw)->notice, 'The payment overdue is told first.');

        $this->statuses->standing = MembershipStatus::Suspended;
        $this->assertSame([AccessReason::Suspended], $this->badge($this->saw)->reasons, 'A suspension is the one reason.');
    }

    public function test_a_registration_that_holds_there_or_a_session_pass_passes_the_step(): void
    {
        $this->certifications->asked = new PlaceCertifications([$this->sawCertification], []);
        $this->registrations->confirmed = [$this->registration()];

        $this->assertTrue($this->badge($this->saw)->allowed, 'A member registered for a class at the saw now (EVT-36).');
        $this->assertFalse($this->badge($this->saw, $this->at->modify('+1 day'))->allowed, 'Outside its window it does not.');

        $this->statuses->standing = MembershipStatus::Lapsed;
        $this->assertTrue($this->badge($this->saw)->allowed, 'A registration that let the person in passes the step.');

        $this->certifications->questions = [];
        $this->registrations->passes[7] = $this->registration();
        $this->assertTrue($this->decision->decide(new AccessQuestion(new Person, $this->at, true, null, AccessCredentialType::SessionPass, 7, $this->saw))->allowed);
        $this->assertSame([], $this->certifications->questions, 'A pass reads its registration alone.');
    }

    public function test_a_member_lacking_the_certification_is_told_the_registration_waits(): void
    {
        $this->certifications->asked = new PlaceCertifications([$this->sawCertification], []);
        $this->registrations->confirmed = [new RegistrationAccess(1, RegistrationState::Confirmed, false, false, true, new SessionAccess([], [11 => true], 900, 900, false), new TimeSpan($this->at, $this->at->modify('+2 hours')), [], null)];

        $result = $this->badge($this->saw);

        $this->assertSame([AccessReason::InstructorNotPresent, AccessReason::CertificationMissing], $result->reasons, 'The registration that would let them on waits for the instructor, which is said first.');
        $this->assertSame(['Not open yet', 'Wait for instructor'], self::lines(AccessWords::of($result, 'Sam Rivera')));
    }

    public function test_hardware_located_nowhere_asks_nothing_and_no_registration_is_read_when_nothing_lacks(): void
    {
        $this->certifications->asked = new PlaceCertifications([$this->sawCertification], []);
        $this->assertTrue($this->badge(null)->allowed);
        $this->assertSame([], $this->certifications->questions);

        $this->certifications->statuses = [2 => CertificationState::Current];
        $this->assertTrue($this->badge($this->saw)->allowed);
        $this->assertSame([], $this->registrations->asked);
    }

    /**
     * Ask about a member's badge at a place.
     *
     * @param  Tool|Area|null  $place  Where the reader is.
     * @param  ?\DateTimeImmutable  $at  The moment; null for the test's.
     */
    private function badge(Tool|Area|null $place, ?\DateTimeImmutable $at = null): AccessResult
    {
        return $this->decision->decide(new AccessQuestion(new Person, $at ?? $this->at, true, null, AccessCredentialType::Badge, 3, $place, $place instanceof Area ? new AreaChain([$place]) : null));
    }

    /**
     * The two lines as a pair.
     *
     * @param  AccessLines  $lines  The lines.
     * @return list<string>
     */
    private static function lines(AccessLines $lines): array
    {
        return [$lines->line1, $lines->line2];
    }

    /**
     * What one area asks.
     *
     * @param  Area  $area  The area.
     * @param  list<Certification>  $required  What it marks as required.
     * @param  list<int>  $inside  What is attached inside it, by row key.
     * @param  list<Certification>  $choices  Those named as choices.
     */
    private function level(Area $area, array $required, array $inside, array $choices = []): AreaCertifications
    {
        return new AreaCertifications($area, $required, $inside, $required === [] ? ($choices === [] ? array_values(array_filter([$this->sawCertification, $this->shopSafety], static fn (Certification $certification): bool => in_array($certification->id, $inside, true))) : $choices) : []);
    }

    /**
     * A registration whose class names the saw, two hours long from the test's moment.
     */
    private function registration(): RegistrationAccess
    {
        return new RegistrationAccess(1, RegistrationState::Confirmed, false, false, true, new SessionAccess([], [11 => false], 900, 900, false), new TimeSpan($this->at, $this->at->modify('+2 hours')), [], null);
    }

    /**
     * An area with a row key and a name.
     *
     * @param  int  $key  Its row key.
     * @param  string  $name  Its name.
     */
    private function area(int $key, string $name): Area
    {
        $area = new Area;
        $area->id = $key;
        $area->name = $name;

        return $area;
    }

    /**
     * A certification with its programs.
     *
     * @param  int  $key  Its row key.
     * @param  string  $name  Its name.
     * @param  ?string  $program  The name of the program that grants it; null for none.
     * @param  ?string  $refresher  The name of the program that refreshes it; null for none.
     */
    private function certification(int $key, string $name, ?string $program, ?string $refresher): Certification
    {
        $certification = new Certification;
        $certification->id = $key;
        $certification->name = $name;
        foreach (['program' => $program, 'refresherProgram' => $refresher] as $relation => $programName) {
            $made = null;
            if ($programName !== null) {
                $made = new Program;
                $made->name = $programName;
            }
            $certification->setRelation($relation, $made);
        }

        return $certification;
    }
}
