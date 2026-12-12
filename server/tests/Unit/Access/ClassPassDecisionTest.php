<?php

declare(strict_types=1);

namespace Tests\Unit\Access;

use App\Enums\Access\AccessCredentialType;
use App\Enums\Access\AccessNotice;
use App\Enums\Access\AccessReason;
use App\Enums\Events\RegistrationState;
use App\Enums\Memberships\MembershipStatus;
use App\Models\Areas\Area;
use App\Models\People\Person;
use App\Models\Tools\Tool;
use App\Services\Access\AccessDecision;
use App\Support\Access\AccessQuestion;
use App\Support\Access\AccessResult;
use App\Support\Access\RegistrationAccess;
use App\Support\Areas\AreaChain;
use App\Support\Events\EventAccess;
use App\Support\Events\MeetingSpan;
use PHPUnit\Framework\TestCase;
use Tests\Support\Access\ScriptedAccessCertifications;
use Tests\Support\Access\ScriptedAccessDoors;
use Tests\Support\Access\ScriptedAccessPresence;
use Tests\Support\Access\ScriptedAccessRegistrations;
use Tests\Support\Access\ScriptedStatuses;
use Tests\Support\Access\ScriptedStepsFiveAndSix;

/**
 * The decider's step 4 for a class pass and for a member registered for a class (docs/design.md ACC-2,
 * EVT-34, EVT-35, EVT-36, D122, D285, D303): each step of a pass in its order with the reason it refuses
 * by; the window's edges, a meeting's start less the time before it and its end with the time after it,
 * the second not included, and between two meetings; a pass that reads its own registration and never a
 * membership; a badge of a member whose membership refuses, let in by a registration at the same place
 * and time, asked for the address at an area as a pass is, the address's reason before the instructor's;
 * a place that waits for an instructor, opened once one of the class's instructors was present there
 * inside the window of the meeting that holds the moment, as the presence answers it, and a tool once one
 * checked the registration in at that meeting, with the presence asked only where the place waits; a
 * registration refunded whole, which lets in neither; and a class whose meetings name their areas, each
 * for a part (EVT-25): each place's window is around the parts of the rows whose area is in its chain, the
 * meeting's where none is, and an instructor's check-in counts by the meeting's window, never the part's.
 */
final class ClassPassDecisionTest extends TestCase
{
    /** The pass's row key in every question. */
    private const int PASS = 7;

    /** The start of the class's one meeting. */
    private \DateTimeImmutable $start;

    private ScriptedStatuses $statuses;

    private ScriptedAccessRegistrations $registrations;

    private ScriptedAccessDoors $doors;

    private ScriptedAccessPresence $presence;

    private Person $teacher;

    private AccessDecision $decision;

    private Area $inner;

    private Area $outside;

    private Area $elsewhere;

    private Tool $lathe;

    private Tool $saw;

    /** An area inside the shop, area 3, which is inside the building, area 1. */
    private Area $booth;

    /** An area in the building that no meeting names. */
    private Area $lounge;

    /** A tool in the shop. */
    private Tool $laser;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->start = new \DateTimeImmutable('@2000000000');
        $this->statuses = new ScriptedStatuses;
        $this->registrations = new ScriptedAccessRegistrations;
        $this->doors = new ScriptedAccessDoors;
        $steps = new ScriptedStepsFiveAndSix;
        $this->presence = $steps->presence;
        $this->teacher = new Person;
        $this->teacher->id = 41;
        $this->decision = new AccessDecision($this->statuses, $this->registrations, $this->doors, new ScriptedAccessCertifications, ...$steps->parts());
        $this->outside = $this->area(1, null);
        $this->inner = $this->area(2, 1);
        $this->elsewhere = $this->area(3, 1);
        $this->lathe = $this->tool(11);
        $this->saw = $this->tool(12);
        $this->booth = $this->area(4, 3);
        $this->lounge = $this->area(5, 1);
        $this->laser = $this->tool(13, 3);
    }

    public function test_a_pass_is_let_in_at_a_place_its_class_names_inside_the_window_and_reads_only_its_registration(): void
    {
        $this->registrations->passes[self::PASS] = $this->registration();

        foreach ([null, MembershipStatus::Lapsed, MembershipStatus::Ended] as $standing) {
            $this->statuses->standing = $standing;
            $this->assertTrue($this->pass($this->inner, $this->start)->allowed);
            $this->assertTrue($this->pass($this->lathe, $this->start)->allowed, 'A tool on the pass alone.');
        }
        $this->assertSame(['ofClassPass'], array_values(array_unique($this->registrations->asked)), 'A pass asks its own registration and nothing else of the person.');
    }

    public function test_a_pass_carries_nothing_of_a_membership(): void
    {
        $this->registrations->passes[self::PASS] = $this->registration();
        $this->registrations->confirmed = [$this->registration(areas: [3])];
        $this->statuses->standing = MembershipStatus::Good;

        $result = $this->pass($this->elsewhere, $this->start);

        $this->assertSame([AccessReason::PassNotValidHere], $result->reasons, 'A member in good standing who shows a pass is held to the pass.');
        $this->assertNotContains('confirmedAround', $this->registrations->asked);
    }

    public function test_each_step_of_a_pass_refuses_by_its_own_reason_in_its_order(): void
    {
        $early = $this->start->modify('-1 hour');
        $cases = [
            'canceled seat' => [$this->registration(state: RegistrationState::Canceled), $this->elsewhere, $early, AccessResult::registrationCanceled(false)],
            'seat not paid' => [$this->registration(state: RegistrationState::AwaitingPayment), $this->inner, $this->start, AccessResult::registrationCanceled(false)],
            'refunded whole' => [$this->registration(refunded: true), $this->elsewhere, $early, AccessResult::registrationRefunded()],
            'refunded whole, of a seat canceled' => [$this->registration(state: RegistrationState::Canceled, refunded: true), $this->inner, $this->start, AccessResult::registrationCanceled(false)],
            'refunded whole, of a class canceled' => [$this->registration(eventCanceled: true, refunded: true), $this->inner, $this->start, AccessResult::registrationCanceled(true)],
            'class canceled' => [$this->registration(state: RegistrationState::Canceled, eventCanceled: true), $this->elsewhere, $early, AccessResult::registrationCanceled(true)],
            'not named' => [$this->registration(addressProven: false), $this->elsewhere, $early, AccessResult::refused(AccessReason::PassNotValidHere)],
            'a tool not named' => [$this->registration(), $this->saw, $this->start, AccessResult::refused(AccessReason::PassNotValidHere)],
            'nowhere' => [$this->registration(), null, $this->start, AccessResult::refused(AccessReason::PassNotValidHere)],
            'early' => [$this->registration(addressProven: false), $this->inner, $early, AccessResult::passNotValidNow($this->start->modify('-900 seconds'))],
            'address' => [$this->registration(addressProven: false), $this->inner, $this->start, AccessResult::refused(AccessReason::AddressNotConfirmed)],
            'address at a tool' => [$this->registration(addressProven: false), $this->lathe, $this->start, AccessResult::allowed()],
            'a tool that waits' => [$this->registration(tools: [11 => true]), $this->lathe, $this->start, AccessResult::refused(AccessReason::InstructorNotPresent)],
            'an outside door that waits' => [$this->registration(areas: [1]), $this->outside, $this->start, AccessResult::refused(AccessReason::InstructorNotPresent), true],
            'an inner area that is an outside door' => [$this->registration(areas: [2]), $this->inner, $this->start, AccessResult::refused(AccessReason::InstructorNotPresent), true],
            'an outside door set to open' => [$this->registration(areas: [1], outsideWaits: false), $this->outside, $this->start, AccessResult::allowed(), true],
            'an outside door and an address unproven' => [$this->registration(areas: [1], outsideWaits: false, addressProven: false), $this->outside, $this->start, AccessResult::refused(AccessReason::AddressNotConfirmed), true],
            'a top area that is no outside door' => [$this->registration(areas: [1], outsideWaits: true), $this->outside, $this->start, AccessResult::allowed(), false],
            'an inner door' => [$this->registration(areas: [2], outsideWaits: true), $this->inner, $this->start, AccessResult::allowed(), false],
            'an area inside a named one' => [$this->registration(areas: [2]), $this->area(4, 2), $this->start, AccessResult::refused(AccessReason::PassNotValidHere), false],
            'an area above a named one' => [$this->registration(areas: [2]), $this->outside, $this->start, AccessResult::refused(AccessReason::PassNotValidHere), false],
            'a class naming no place, at an area' => [$this->registration(areas: [], tools: []), $this->inner, $this->start, AccessResult::refused(AccessReason::PassNotValidHere), false],
            'a class naming no place, at a tool' => [$this->registration(areas: [], tools: []), $this->lathe, $this->start, AccessResult::refused(AccessReason::PassNotValidHere), false],
        ];

        foreach ($cases as $name => [$registration, $place, $at, $expected]) {
            $this->registrations->passes[self::PASS] = $registration;

            $this->assertEquals($expected, $this->pass($place, $at, $cases[$name][4] ?? false), $name);
        }
    }

    public function test_the_window_opens_at_its_start_and_closes_before_its_end_and_says_when_the_next_opens(): void
    {
        $second = $this->start->modify('+7 days');
        $this->registrations->passes[self::PASS] = $this->registration(before: 600, after: 1200, meetings: [
            new MeetingSpan($this->start, $this->start->modify('+2 hours')),
            new MeetingSpan($second, $second->modify('+2 hours')),
        ]);
        $opens = $this->start->modify('-600 seconds');
        $closes = $this->start->modify('+2 hours 1200 seconds');

        $this->assertEquals(AccessResult::passNotValidNow($opens), $this->pass($this->inner, $opens->modify('-1 second')));
        $this->assertTrue($this->pass($this->inner, $opens)->allowed, 'The window opens at its first moment.');
        $this->assertTrue($this->pass($this->inner, $closes->modify('-1 second'))->allowed);
        $this->assertEquals(AccessResult::passNotValidNow($second->modify('-600 seconds')), $this->pass($this->inner, $closes), 'It closes at its last moment, and the next meeting\'s window is said.');
        $this->assertTrue($this->pass($this->inner, $second)->allowed);
        $this->assertEquals(AccessResult::passNotValidNow(null), $this->pass($this->inner, $second->modify('+2 hours 1200 seconds')), 'After the last window none is left.');
    }

    public function test_a_moved_class_moves_its_window(): void
    {
        $moved = $this->start->modify('+3 days');
        $this->registrations->passes[self::PASS] = $this->registration();
        $this->assertTrue($this->pass($this->inner, $this->start)->allowed);

        $this->registrations->passes[self::PASS] = $this->registration(meetings: [new MeetingSpan($moved, $moved->modify('+2 hours'))]);

        $this->assertEquals(AccessResult::passNotValidNow($moved->modify('-900 seconds')), $this->pass($this->inner, $this->start));
        $this->assertTrue($this->pass($this->inner, $moved)->allowed);
    }

    public function test_a_suspension_and_a_place_out_of_service_come_before_the_pass(): void
    {
        $this->registrations->passes[self::PASS] = $this->registration(state: RegistrationState::Canceled);
        $this->statuses->standing = MembershipStatus::Suspended;
        $this->assertSame([AccessReason::Suspended], $this->pass($this->inner, $this->start)->reasons);

        $this->statuses->standing = null;
        $question = new AccessQuestion(new Person, $this->start, false, null, AccessCredentialType::ClassPass, self::PASS, $this->inner, $this->chainOf($this->inner));
        $this->assertSame([AccessReason::OutOfService], $this->decision->decide($question)->reasons);
        $this->assertSame([], $this->registrations->asked, 'Neither reads the registration.');
    }

    public function test_a_tool_in_use_refuses_a_pass_alone_after_out_of_service_and_before_its_registration(): void
    {
        $this->registrations->passes[self::PASS] = $this->registration(state: RegistrationState::Canceled);
        $this->statuses->standing = null;

        $inUse = new AccessQuestion(new Person, $this->start, true, null, AccessCredentialType::ClassPass, self::PASS, $this->inner, $this->chainOf($this->inner), inUse: true);
        $this->assertSame([AccessReason::InUse], $this->decision->decide($inUse)->reasons);
        $both = new AccessQuestion(new Person, $this->start, false, null, AccessCredentialType::ClassPass, self::PASS, $this->inner, $this->chainOf($this->inner), inUse: true);
        $this->assertSame([AccessReason::OutOfService], $this->decision->decide($both)->reasons);
        $this->assertSame([], $this->registrations->asked, 'Neither reads the registration.');
    }

    public function test_a_pass_no_longer_on_file_is_nobodys(): void
    {
        $this->assertSame([AccessReason::CredentialUnknown], $this->pass($this->inner, $this->start)->reasons);
    }

    public function test_a_class_pass_is_asked_about_by_its_record(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new AccessQuestion(new Person, $this->start, true, null, AccessCredentialType::ClassPass, null, $this->inner, $this->chainOf($this->inner));
    }

    public function test_a_members_badge_is_let_in_by_a_registration_where_the_membership_refuses(): void
    {
        $this->statuses->standing = MembershipStatus::Lapsed;
        $this->registrations->confirmed = [$this->registration(addressProven: false)];

        $this->assertSame([AccessReason::AddressNotConfirmed], $this->badge($this->inner, $this->start)->reasons, 'A door asks the address of a member\'s registration as of a pass.');
        $this->assertTrue($this->badge($this->lathe, $this->start)->allowed, 'A tool asks nothing of it.');
        $this->registrations->confirmed = [$this->registration()];
        $this->assertTrue($this->badge($this->inner, $this->start)->allowed, 'Proven, it lets the member in.');
        $this->assertSame([AccessReason::MembershipLapsed], $this->badge($this->elsewhere, $this->start)->reasons, 'Not named: the membership\'s reason.');
        $this->assertSame([AccessReason::MembershipLapsed], $this->badge($this->inner, $this->start->modify('-1 hour'))->reasons, 'Outside the window: the membership\'s reason.');

        $this->registrations->confirmed = [$this->registration(tools: [11 => true])];
        $this->assertSame([AccessReason::InstructorNotPresent], $this->badge($this->lathe, $this->start)->reasons, 'A registration that waits on an instructor alone says so.');

        $this->registrations->confirmed = [$this->registration(tools: [11 => true]), $this->registration(tools: [11 => false])];
        $this->assertTrue($this->badge($this->lathe, $this->start)->allowed, 'One that holds allows.');

        $this->registrations->confirmed = [$this->registration(state: RegistrationState::Canceled), $this->registration(eventCanceled: true)];
        $this->assertSame([AccessReason::MembershipLapsed], $this->badge($this->inner, $this->start)->reasons, 'Neither a canceled seat nor a canceled class lets anyone in.');
    }

    public function test_a_place_that_waits_opens_once_an_instructor_of_the_class_is_present_inside_the_window(): void
    {
        $this->registrations->passes[self::PASS] = $this->registration(areas: [1], tools: [11 => true], instructors: [$this->teacher]);
        $at = $this->start->modify('+10 minutes');

        $this->assertSame([AccessReason::InstructorNotPresent], $this->pass($this->outside, $at, true)->reasons, 'Nobody present.');
        $this->assertSame([AccessReason::InstructorNotPresent], $this->pass($this->lathe, $at)->reasons);
        $this->assertSame(
            [[$this->outside, 1500, $at], [$this->lathe, 1500, $at]],
            array_map(static fn (array $question): array => [$question['place'], $question['seconds'], $question['at']], $this->presence->questions),
            'Asked at the place itself, over the seconds from the window\'s opening, a quarter of an hour before the start, up to the moment.',
        );
        $this->presence->present = [$this->teacher];
        $this->assertTrue($this->pass($this->outside, $at, true)->allowed);
        $this->assertTrue($this->pass($this->lathe, $at)->allowed);

        $this->registrations->passes[self::PASS] = $this->registration(areas: [1], tools: [11 => true]);
        $this->assertSame([AccessReason::InstructorNotPresent], $this->pass($this->lathe, $at)->reasons, 'Someone present who does not teach the class does not count.');
    }

    public function test_the_window_that_counts_is_the_meeting_that_holds_the_moment_and_the_one_that_opened_first(): void
    {
        $second = $this->start->modify('+1 hour');
        $this->registrations->passes[self::PASS] = $this->registration(tools: [11 => true], before: 1800, meetings: [
            new MeetingSpan($this->start, $this->start->modify('+2 hours')),
            new MeetingSpan($second, $second->modify('+2 hours')),
        ], instructors: [$this->teacher]);
        $at = $this->start->modify('+90 minutes');

        $this->pass($this->lathe, $at);

        $this->assertSame([7200], array_column($this->presence->questions, 'seconds'), 'Both windows hold the moment, and the first opened, half an hour before the first meeting.');
    }

    public function test_a_tool_that_waits_opens_once_an_instructor_checked_the_registration_in_inside_a_window_that_holds_the_moment(): void
    {
        $second = $this->start->modify('+7 days');
        $meetings = [new MeetingSpan($this->start, $this->start->modify('+2 hours')), new MeetingSpan($second, $second->modify('+2 hours'))];
        $this->registrations->passes[self::PASS] = $this->registration(areas: [1], tools: [11 => true], meetings: $meetings, instructors: [$this->teacher], instructorCheckIns: [1 => $second->modify('+5 minutes')]);

        $this->assertSame([AccessReason::InstructorNotPresent], $this->pass($this->lathe, $this->start)->reasons, 'A check-in at another meeting does not count.');
        $this->assertSame([AccessReason::InstructorNotPresent], $this->pass($this->lathe, $second)->reasons, 'Nor one not made yet at the moment asked about.');
        $this->presence->questions = [];
        $this->assertTrue($this->pass($this->lathe, $second->modify('+5 minutes'))->allowed, 'Checked in at the meeting whose window it is.');
        $this->assertSame([], $this->presence->questions, 'Nobody need be present then.');
        $this->assertSame([AccessReason::InstructorNotPresent], $this->pass($this->outside, $second->modify('+10 minutes'), true)->reasons, 'A check-in opens no outside door.');
    }

    public function test_a_check_in_made_before_its_window_opened_does_not_count(): void
    {
        $opens = $this->start->modify('-900 seconds');
        $this->registrations->passes[self::PASS] = $this->registration(tools: [11 => true], instructors: [$this->teacher], instructorCheckIns: [0 => $this->start->modify('-3 days')]);
        $this->assertSame([AccessReason::InstructorNotPresent], $this->pass($this->lathe, $this->start)->reasons, 'An early check-in, days ahead.');

        $this->registrations->passes[self::PASS] = $this->registration(tools: [11 => true], instructors: [$this->teacher], instructorCheckIns: [0 => $opens->modify('-1 second')]);
        $this->assertSame([AccessReason::InstructorNotPresent], $this->pass($this->lathe, $this->start)->reasons, 'A second before the opening.');
        $this->registrations->passes[self::PASS] = $this->registration(tools: [11 => true], instructors: [$this->teacher], instructorCheckIns: [0 => $opens]);
        $this->assertTrue($this->pass($this->lathe, $this->start)->allowed, 'At the opening.');
    }

    public function test_a_check_in_at_a_later_meeting_counts_while_an_earlier_window_still_holds_the_moment(): void
    {
        $second = $this->start->modify('+2 hours');
        $meetings = [new MeetingSpan($this->start, $this->start->modify('+2 hours')), new MeetingSpan($second, $second->modify('+2 hours'))];
        $this->registrations->passes[self::PASS] = $this->registration(tools: [11 => true], meetings: $meetings, instructors: [$this->teacher], instructorCheckIns: [1 => $second->modify('-10 minutes')]);

        $this->assertTrue($this->pass($this->lathe, $second->modify('-5 minutes'))->allowed, 'Both windows hold the moment, and the check-in was made inside the second.');
    }

    public function test_one_presence_read_answers_every_registration_that_waits_at_the_place_each_by_its_own_window(): void
    {
        $this->statuses->standing = MembershipStatus::Lapsed;
        $other = new Person;
        $other->id = 42;
        $this->registrations->confirmed = [
            $this->registration(tools: [11 => true], before: 1800, instructors: [$this->teacher]),
            $this->registration(tools: [11 => true], instructors: [$other]),
        ];
        $this->presence->present = [$other];
        $this->presence->lastAt = [42 => $this->start->modify('-1200 seconds')];

        $this->assertSame([AccessReason::InstructorNotPresent], $this->badge($this->lathe, $this->start)->reasons, 'The second class\'s instructor came before its own window opened.');
        $this->assertSame([1800], array_column($this->presence->questions, 'seconds'), 'One read, over the window that opened first.');
        $this->presence->present = [$this->teacher];
        $this->presence->lastAt = [41 => $this->start->modify('-1200 seconds')];
        $this->assertTrue($this->badge($this->lathe, $this->start)->allowed, 'Inside the first class\'s window.');
    }

    public function test_a_member_with_access_of_their_own_is_let_in_whatever_their_registration_waits_on(): void
    {
        $this->statuses->standing = MembershipStatus::Good;
        $this->registrations->confirmed = [$this->registration(areas: [1], tools: [11 => true], addressProven: false, instructors: [$this->teacher])];
        $this->doors->outside = [1];

        $this->assertTrue($this->badge($this->outside, $this->start)->allowed);
        $this->assertTrue($this->badge($this->lathe, $this->start)->allowed);
        $this->assertSame([], $this->registrations->asked, 'The registration is never read.');
    }

    public function test_the_presence_is_asked_only_where_the_place_waits(): void
    {
        $this->registrations->passes[self::PASS] = $this->registration(areas: [1, 2], tools: [11 => false], instructors: [$this->teacher]);

        $this->assertTrue($this->pass($this->lathe, $this->start)->allowed);
        $this->assertTrue($this->pass($this->inner, $this->start, false)->allowed);
        $this->registrations->passes[self::PASS] = $this->registration(areas: [1], outsideWaits: false, instructors: [$this->teacher]);
        $this->assertTrue($this->pass($this->outside, $this->start, true)->allowed);

        $this->assertSame([], $this->presence->questions);
    }

    public function test_a_members_registration_stopped_at_the_address_is_said_before_one_stopped_at_the_instructor(): void
    {
        $this->statuses->standing = MembershipStatus::Lapsed;
        $waits = $this->registration(areas: [1], instructors: [$this->teacher]);
        $unproven = $this->registration(areas: [1], outsideWaits: false, addressProven: false);
        $this->doors->outside = [1];

        foreach ([[$waits, $unproven], [$unproven, $waits]] as $registrations) {
            $this->registrations->confirmed = $registrations;
            $this->assertSame([AccessReason::AddressNotConfirmed], $this->badge($this->outside, $this->start)->reasons);
        }
        $this->registrations->confirmed = [$waits];
        $this->assertSame([AccessReason::InstructorNotPresent], $this->badge($this->outside, $this->start)->reasons);
        $this->presence->present = [$this->teacher];
        $this->assertTrue($this->badge($this->outside, $this->start)->allowed, 'The same rule as a pass\'s.');
        $this->registrations->confirmed = [$this->registration(areas: [1], state: RegistrationState::Canceled, addressProven: false)];
        $this->assertSame([AccessReason::MembershipLapsed], $this->badge($this->outside, $this->start)->reasons, 'A registration that stopped before the address gives the membership\'s reason.');
    }

    public function test_a_registration_refunded_whole_lets_in_neither_its_pass_nor_its_members_badge(): void
    {
        $this->statuses->standing = MembershipStatus::Lapsed;
        $this->registrations->passes[self::PASS] = $this->registration(refunded: true);
        $this->registrations->confirmed = [$this->registration(refunded: true)];

        $this->assertEquals(AccessResult::registrationRefunded(), $this->pass($this->inner, $this->start), 'At a door.');
        $this->assertEquals(AccessResult::registrationRefunded(), $this->pass($this->lathe, $this->start), 'At a tool.');
        $this->assertSame([AccessReason::MembershipLapsed], $this->badge($this->inner, $this->start)->reasons, 'The badge has the membership\'s reason.');
        $this->assertSame([AccessReason::MembershipLapsed], $this->badge($this->lathe, $this->start)->reasons);

        $this->registrations->confirmed = [$this->registration(refunded: true), $this->registration()];
        $this->assertTrue($this->badge($this->inner, $this->start)->allowed, 'Another registration that holds still lets the member in.');
        $this->registrations->passes[self::PASS] = $this->registration();
        $this->assertTrue($this->pass($this->inner, $this->start)->allowed, 'Not refunded, the same pass lets in.');
    }

    public function test_a_registration_lifts_no_suspension_no_mark_out_of_service_and_no_refusal_of_the_badge_itself(): void
    {
        $this->registrations->confirmed = [$this->registration()];
        $this->statuses->standing = MembershipStatus::Suspended;
        $this->assertSame([AccessReason::Suspended], $this->badge($this->inner, $this->start)->reasons);

        $this->statuses->standing = MembershipStatus::Lapsed;
        foreach ([AccessReason::BadgeExpired, AccessReason::BadgeReplayed, AccessReason::EnrollmentRevoked] as $reason) {
            $refused = new AccessQuestion(new Person, $this->start, true, $reason, AccessCredentialType::Badge, 3, $this->inner, $this->chainOf($this->inner));
            $this->assertSame([$reason], $this->decision->decide($refused)->reasons, $reason->value);
        }
        $this->assertSame([], $this->registrations->asked, 'A suspension and a refusal of the badge itself read no registration.');
        $outOfService = new AccessQuestion(new Person, $this->start, false, null, AccessCredentialType::Badge, 3, $this->inner, $this->chainOf($this->inner));
        $this->assertSame([AccessReason::OutOfService], $this->decision->decide($outOfService)->reasons, 'Out of service is the one reason given: every reason is gathered from there on, and the registration answers for the membership\'s.');
        $this->assertTrue($this->badge($this->inner, $this->start)->allowed, 'The same registration allows once nothing comes before it.');
    }

    public function test_the_decider_asks_whether_a_door_is_an_outside_door_only_where_a_registration_there_sets_its_outside_doors_to_wait(): void
    {
        $this->registrations->passes[self::PASS] = $this->registration(areas: [2], outsideWaits: false);
        $this->doors->outside = [2];
        $this->assertTrue($this->decision->decide(new AccessQuestion(new Person, $this->start, true, null, AccessCredentialType::ClassPass, self::PASS, $this->inner, $this->chainOf($this->inner)))->allowed);
        $this->assertTrue($this->pass($this->lathe, $this->start, false)->allowed);
        $this->statuses->standing = MembershipStatus::Good;
        $this->assertTrue($this->badge($this->inner, $this->start)->allowed);
        $this->assertSame([], $this->doors->asked, 'Not for a class that opens its outside doors, a tool, or a member in good standing.');

        $this->registrations->passes[self::PASS] = $this->registration(areas: [2]);
        $this->doors->outside = [2];
        $this->assertSame([AccessReason::InstructorNotPresent], $this->decision->decide(new AccessQuestion(new Person, $this->start, true, null, AccessCredentialType::ClassPass, self::PASS, $this->inner, $this->chainOf($this->inner)))->reasons, 'The question carries nothing of the door: the decider asks, and an outside door waits.');
        $this->assertSame([2], $this->doors->asked);
    }

    public function test_a_member_in_good_standing_is_let_in_with_no_registration_asked(): void
    {
        $this->statuses->standing = MembershipStatus::Grace;

        $result = $this->badge($this->elsewhere, $this->start);

        $this->assertSame([true, AccessNotice::PaymentOverdue], [$result->allowed, $result->notice]);
        $this->assertSame([], $this->registrations->asked);
    }

    public function test_the_classroom_s_door_opens_for_its_part_alone_and_after_it_names_the_next_opening(): void
    {
        $this->registrations->passes[self::PASS] = $this->partsRegistration();
        $sixPm = $this->start;

        $this->assertTrue($this->pass($this->inner, $sixPm->modify('-15 minutes'))->allowed, 'Its part\'s window opens a quarter of an hour before 6.');
        $this->assertTrue($this->pass($this->inner, $sixPm->modify('+74 minutes'))->allowed, 'And closes a quarter of an hour after 7.');
        $after = $this->pass($this->inner, $sixPm->modify('+75 minutes'));
        $this->assertSame([AccessReason::PassNotValidNow], $after->reasons, 'Refused after its part, while the meeting goes on.');
        $this->assertEquals($sixPm->modify('+7 days -15 minutes'), $after->opensAt, 'The next opening is the next meeting\'s classroom part.');
    }

    public function test_a_tool_in_the_shop_and_an_area_inside_it_open_for_the_shop_s_part_alone(): void
    {
        $this->registrations->passes[self::PASS] = $this->partsRegistration();
        $sixPm = $this->start;

        foreach (['the laser' => $this->laser, 'the paint booth' => $this->booth] as $what => $place) {
            $before = $this->pass($place, $sixPm->modify('+30 minutes'));
            $this->assertSame([AccessReason::PassNotValidNow], $before->reasons, $what.' is shut during the classroom\'s part.');
            $this->assertEquals($sixPm->modify('+45 minutes'), $before->opensAt, $what.' opens a quarter of an hour before 7.');
            $this->assertTrue($this->pass($place, $sixPm->modify('+45 minutes'))->allowed, $what);
            $this->assertTrue($this->pass($place, $sixPm->modify('+194 minutes'))->allowed, $what.' until a quarter of an hour after 9.');
        }
    }

    public function test_a_door_above_every_area_named_and_a_listed_area_on_no_row_keep_the_whole_meeting(): void
    {
        $this->registrations->passes[self::PASS] = $this->partsRegistration();
        $sixPm = $this->start;

        foreach (['the building' => $this->outside, 'the lounge' => $this->lounge] as $what => $place) {
            $this->assertTrue($this->pass($place, $sixPm->modify('-15 minutes'))->allowed, $what);
            $this->assertTrue($this->pass($place, $sixPm->modify('+90 minutes'))->allowed, $what);
            $this->assertTrue($this->pass($place, $sixPm->modify('+194 minutes'))->allowed, $what);
            $this->assertSame([AccessReason::PassNotValidNow], $this->pass($place, $sixPm->modify('+195 minutes'))->reasons, $what);
        }
    }

    public function test_an_area_named_for_two_parts_opens_for_both_and_between_them_names_the_second(): void
    {
        $sixPm = $this->start;
        $meeting = new MeetingSpan($sixPm, $sixPm->modify('+3 hours'));
        $this->registrations->passes[self::PASS] = $this->registration(areas: [1, 2], meetings: [$meeting], heldParts: [0 => [
            ['areaKey' => 2, 'span' => new MeetingSpan($sixPm, $sixPm->modify('+1 hour'))],
            ['areaKey' => 2, 'span' => new MeetingSpan($sixPm->modify('+2 hours'), $sixPm->modify('+3 hours'))],
        ]]);

        $this->assertTrue($this->pass($this->inner, $sixPm->modify('+30 minutes'))->allowed, '6 to 7.');
        $between = $this->pass($this->inner, $sixPm->modify('+90 minutes'));
        $this->assertSame([AccessReason::PassNotValidNow], $between->reasons, '7:30 is in neither part.');
        $this->assertEquals($sixPm->modify('+105 minutes'), $between->opensAt, 'The next opening is 8 less the window.');
        $this->assertTrue($this->pass($this->inner, $sixPm->modify('+150 minutes'))->allowed, '8 to 9.');
    }

    public function test_a_check_in_in_the_classroom_counts_at_the_laser_in_the_shop_s_part_by_the_meeting_s_window(): void
    {
        $sixPm = $this->start;
        $this->registrations->passes[self::PASS] = $this->partsRegistration(tools: [13 => true], instructorCheckIns: [0 => $sixPm->modify('+5 minutes')]);

        $this->assertTrue($this->pass($this->laser, $sixPm->modify('+70 minutes'))->allowed, 'Checked in at 6:05, let in at the laser at 7:10, though the shop\'s part opened at 6:45.');
        $this->assertSame([], $this->presence->questions, 'Nobody need be present then.');

        $this->registrations->passes[self::PASS] = $this->partsRegistration(tools: [13 => true], instructors: [$this->teacher], instructorCheckIns: [0 => $sixPm->modify('-16 minutes')]);
        $this->assertSame([AccessReason::InstructorNotPresent], $this->pass($this->laser, $sixPm->modify('+70 minutes'))->reasons, 'One made before the meeting\'s window opened does not count.');
    }

    public function test_an_outside_door_held_for_a_part_waits_for_an_instructor_present_inside_that_part_s_window(): void
    {
        $sixPm = $this->start;
        $this->registrations->passes[self::PASS] = $this->partsRegistration(instructors: [$this->teacher]);
        $at = $sixPm->modify('+70 minutes');

        $this->assertSame([AccessReason::InstructorNotPresent], $this->pass($this->elsewhere, $at, true)->reasons);
        $this->assertSame([[$this->elsewhere, 1500, $at]], array_map(static fn (array $question): array => [$question['place'], $question['seconds'], $question['at']], $this->presence->questions), 'Asked over the part\'s window, from a quarter of an hour before 7.');
        $this->assertSame([AccessReason::PassNotValidNow], $this->pass($this->elsewhere, $sixPm->modify('-15 minutes'), true)->reasons, 'Shut before its part: the way in is named for the whole meeting.');
        $this->presence->present = [$this->teacher];
        $this->assertTrue($this->pass($this->elsewhere, $at, true)->allowed);
    }

    /**
     * A registration of a class held 6 to 9 in two weeks running, each meeting naming the classroom, area 2,
     * from 6 to 7 and the shop, area 3, from 7 to 9; its access lists the building, both areas, the booth
     * inside the shop, the lounge, which no meeting names, and the laser in the shop.
     *
     * @param  array<int, bool>  $tools  The tools named and whether each waits.
     * @param  list<Person>  $instructors  Who teaches the class.
     * @param  array<int, \DateTimeImmutable>  $instructorCheckIns  When an instructor checked it in, by the meeting's index.
     */
    private function partsRegistration(array $tools = [13 => false], array $instructors = [], array $instructorCheckIns = []): RegistrationAccess
    {
        $meetings = [];
        $parts = [];
        foreach ([0, 7] as $index => $days) {
            $start = $this->start->modify("+{$days} days");
            $meetings[] = new MeetingSpan($start, $start->modify('+3 hours'));
            $parts[$index] = [
                ['areaKey' => 2, 'span' => new MeetingSpan($start, $start->modify('+1 hour'))],
                ['areaKey' => 3, 'span' => new MeetingSpan($start->modify('+1 hour'), $start->modify('+3 hours'))],
            ];
        }

        return $this->registration(areas: [1, 2, 3, 4, 5], tools: $tools, meetings: $meetings, instructors: $instructors, instructorCheckIns: $instructorCheckIns, heldParts: $parts);
    }

    /**
     * Ask about the pass at a place and a moment.
     *
     * @param  Tool|Area|null  $place  Where the reader is.
     * @param  \DateTimeImmutable  $at  The moment.
     * @param  bool  $outsideDoor  Whether the area is at an outside door, as the doors answer.
     */
    private function pass(Tool|Area|null $place, \DateTimeImmutable $at, bool $outsideDoor = false): AccessResult
    {
        $this->doors->outside = $outsideDoor && $place instanceof Area ? [$place->id] : [];

        return $this->decision->decide(new AccessQuestion(new Person, $at, true, null, AccessCredentialType::ClassPass, self::PASS, $place, $this->chainOf($place)));
    }

    /**
     * Ask about a member's badge at a place and a moment.
     *
     * @param  Tool|Area|null  $place  Where the reader is.
     * @param  \DateTimeImmutable  $at  The moment.
     */
    private function badge(Tool|Area|null $place, \DateTimeImmutable $at): AccessResult
    {
        return $this->decision->decide(new AccessQuestion(new Person, $at, true, null, AccessCredentialType::Badge, 3, $place, $this->chainOf($place)));
    }

    /**
     * A registration as access reads it, of a class that by default names the inner area and the lathe on
     * the pass alone, with one meeting of two hours at the start and a quarter of an hour either side.
     *
     * @param  list<int>  $areas  The areas named, by row key.
     * @param  array<int, bool>  $tools  The tools named and whether each waits, by row key.
     * @param  int  $before  The seconds before a meeting.
     * @param  int  $after  The seconds after a meeting.
     * @param  bool  $outsideWaits  Whether an outside door waits for an instructor.
     * @param  ?list<MeetingSpan>  $meetings  The meetings; null for the one at the start.
     * @param  RegistrationState  $state  Where it stands.
     * @param  bool  $eventCanceled  Whether the class is canceled.
     * @param  bool  $addressProven  Whether its address is proven.
     * @param  bool  $refunded  Whether everything paid for it has gone back.
     * @param  list<Person>  $instructors  Who teaches the class.
     * @param  array<int, \DateTimeImmutable>  $instructorCheckIns  When an instructor checked it in, by the meeting's index.
     * @param  array<int, list<array{areaKey: int, span: MeetingSpan}>>  $heldParts  Each meeting's areas and their spans, by the meeting's index; none for a class whose meetings name none.
     */
    private function registration(array $areas = [2], array $tools = [11 => false], int $before = 900, int $after = 900, bool $outsideWaits = true, ?array $meetings = null, RegistrationState $state = RegistrationState::Confirmed, bool $eventCanceled = false, bool $addressProven = true, bool $refunded = false, array $instructors = [], array $instructorCheckIns = [], array $heldParts = []): RegistrationAccess
    {
        return new RegistrationAccess(1, $state, $eventCanceled, $refunded, $addressProven, new EventAccess($areas, $tools, $before, $after, $outsideWaits), $meetings ?? [new MeetingSpan($this->start, $this->start->modify('+2 hours'))], $instructors, $instructorCheckIns, $heldParts);
    }

    /**
     * An area with a row key, inside another or at the top.
     *
     * @param  int  $key  Its row key.
     * @param  ?int  $parent  The area it is inside; null for the top.
     */
    private function area(int $key, ?int $parent): Area
    {
        $area = new Area;
        $area->id = $key;
        $area->parent_id = $parent;

        return $area;
    }

    /**
     * A place's chain as an asker reads it: an area and every area above it, or a tool's area's; null for a
     * tool in no area, and for no place.
     *
     * @param  Tool|Area|null  $place  The place.
     */
    private function chainOf(Tool|Area|null $place): ?AreaChain
    {
        $above = [$this->outside->id => $this->outside, $this->elsewhere->id => $this->elsewhere];

        return match (true) {
            $place instanceof Area => AreaChain::of($place, $above),
            $place instanceof Tool && $place->area_id !== null => AreaChain::of($above[$place->area_id], $above),
            default => null,
        };
    }

    /**
     * A tool with a row key, in no area or in one of those above.
     *
     * @param  int  $key  Its row key.
     * @param  ?int  $areaKey  The area it is in; null for none.
     */
    private function tool(int $key, ?int $areaKey = null): Tool
    {
        $tool = new Tool;
        $tool->id = $key;
        $tool->area_id = $areaKey;

        return $tool;
    }
}
