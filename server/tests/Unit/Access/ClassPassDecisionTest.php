<?php

declare(strict_types=1);

namespace Tests\Unit\Access;

use App\Enums\Access\AccessCredentialType;
use App\Enums\Access\AccessNotice;
use App\Enums\Access\AccessReason;
use App\Enums\EventGround\RegistrationState;
use App\Enums\Memberships\Standing;
use App\Models\Areas\Area;
use App\Models\People\Person;
use App\Models\Tools\Tool;
use App\Services\Access\AccessDecision;
use App\Support\Access\AccessAnswer;
use App\Support\Access\AccessQuestion;
use App\Support\Access\RegistrationAccess;
use App\Support\Areas\AreaChain;
use App\Support\EventGround\EventAccess;
use App\Support\Events\MeetingSpan;
use PHPUnit\Framework\TestCase;
use Tests\Support\Access\ScriptedAccessCertifications;
use Tests\Support\Access\ScriptedAccessDoors;
use Tests\Support\Access\ScriptedAccessPresence;
use Tests\Support\Access\ScriptedAccessRegistrations;
use Tests\Support\Access\ScriptedStandings;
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
 * checked the registration in at that meeting, with the presence asked only where the place waits; and a
 * registration refunded whole, which lets in neither.
 */
final class ClassPassDecisionTest extends TestCase
{
    /** The pass's row key in every question. */
    private const int PASS = 7;

    /** The start of the class's one meeting. */
    private \DateTimeImmutable $start;

    private ScriptedStandings $standings;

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

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->start = new \DateTimeImmutable('@2000000000');
        $this->standings = new ScriptedStandings;
        $this->registrations = new ScriptedAccessRegistrations;
        $this->doors = new ScriptedAccessDoors;
        $steps = new ScriptedStepsFiveAndSix;
        $this->presence = $steps->presence;
        $this->teacher = new Person;
        $this->teacher->id = 41;
        $this->decision = new AccessDecision($this->standings, $this->registrations, $this->doors, new ScriptedAccessCertifications, ...$steps->parts());
        $this->outside = $this->area(1, null);
        $this->inner = $this->area(2, 1);
        $this->elsewhere = $this->area(3, 1);
        $this->lathe = $this->tool(11);
        $this->saw = $this->tool(12);
    }

    public function test_a_pass_is_let_in_at_a_place_its_class_names_inside_the_window_and_reads_only_its_registration(): void
    {
        $this->registrations->passes[self::PASS] = $this->registration();

        foreach ([null, Standing::Lapsed, Standing::Ended] as $standing) {
            $this->standings->standing = $standing;
            $this->assertTrue($this->pass($this->inner, $this->start)->allowed);
            $this->assertTrue($this->pass($this->lathe, $this->start)->allowed, 'A tool on the pass alone.');
        }
        $this->assertSame(['ofClassPass'], array_values(array_unique($this->registrations->asked)), 'A pass asks its own registration and nothing else of the person.');
    }

    public function test_a_pass_carries_nothing_of_a_membership(): void
    {
        $this->registrations->passes[self::PASS] = $this->registration();
        $this->registrations->confirmed = [$this->registration(areas: [3])];
        $this->standings->standing = Standing::Good;

        $answer = $this->pass($this->elsewhere, $this->start);

        $this->assertSame([AccessReason::PassNotValidHere], $answer->reasons, 'A member in good standing who shows a pass is held to the pass.');
        $this->assertNotContains('confirmedAround', $this->registrations->asked);
    }

    public function test_each_step_of_a_pass_refuses_by_its_own_reason_in_its_order(): void
    {
        $early = $this->start->modify('-1 hour');
        $cases = [
            'canceled seat' => [$this->registration(state: RegistrationState::Canceled), $this->elsewhere, $early, AccessAnswer::registrationCanceled(false)],
            'seat not paid' => [$this->registration(state: RegistrationState::AwaitingPayment), $this->inner, $this->start, AccessAnswer::registrationCanceled(false)],
            'refunded whole' => [$this->registration(refunded: true), $this->elsewhere, $early, AccessAnswer::registrationRefunded()],
            'refunded whole, of a seat canceled' => [$this->registration(state: RegistrationState::Canceled, refunded: true), $this->inner, $this->start, AccessAnswer::registrationCanceled(false)],
            'refunded whole, of a class canceled' => [$this->registration(eventCanceled: true, refunded: true), $this->inner, $this->start, AccessAnswer::registrationCanceled(true)],
            'class canceled' => [$this->registration(state: RegistrationState::Canceled, eventCanceled: true), $this->elsewhere, $early, AccessAnswer::registrationCanceled(true)],
            'not named' => [$this->registration(addressProven: false), $this->elsewhere, $early, AccessAnswer::refused(AccessReason::PassNotValidHere)],
            'a tool not named' => [$this->registration(), $this->saw, $this->start, AccessAnswer::refused(AccessReason::PassNotValidHere)],
            'nowhere' => [$this->registration(), null, $this->start, AccessAnswer::refused(AccessReason::PassNotValidHere)],
            'early' => [$this->registration(addressProven: false), $this->inner, $early, AccessAnswer::passNotValidNow($this->start->modify('-900 seconds'))],
            'address' => [$this->registration(addressProven: false), $this->inner, $this->start, AccessAnswer::refused(AccessReason::AddressNotConfirmed)],
            'address at a tool' => [$this->registration(addressProven: false), $this->lathe, $this->start, AccessAnswer::allowed()],
            'a tool that waits' => [$this->registration(tools: [11 => true]), $this->lathe, $this->start, AccessAnswer::refused(AccessReason::InstructorNotPresent)],
            'an outside door that waits' => [$this->registration(areas: [1]), $this->outside, $this->start, AccessAnswer::refused(AccessReason::InstructorNotPresent), true],
            'an inner area that is an outside door' => [$this->registration(areas: [2]), $this->inner, $this->start, AccessAnswer::refused(AccessReason::InstructorNotPresent), true],
            'an outside door set to open' => [$this->registration(areas: [1], outsideWaits: false), $this->outside, $this->start, AccessAnswer::allowed(), true],
            'an outside door and an address unproven' => [$this->registration(areas: [1], outsideWaits: false, addressProven: false), $this->outside, $this->start, AccessAnswer::refused(AccessReason::AddressNotConfirmed), true],
            'a top area that is no outside door' => [$this->registration(areas: [1], outsideWaits: true), $this->outside, $this->start, AccessAnswer::allowed(), false],
            'an inner door' => [$this->registration(areas: [2], outsideWaits: true), $this->inner, $this->start, AccessAnswer::allowed(), false],
            'an area inside a named one' => [$this->registration(areas: [2]), $this->area(4, 2), $this->start, AccessAnswer::refused(AccessReason::PassNotValidHere), false],
            'an area above a named one' => [$this->registration(areas: [2]), $this->outside, $this->start, AccessAnswer::refused(AccessReason::PassNotValidHere), false],
            'a class naming no place, at an area' => [$this->registration(areas: [], tools: []), $this->inner, $this->start, AccessAnswer::refused(AccessReason::PassNotValidHere), false],
            'a class naming no place, at a tool' => [$this->registration(areas: [], tools: []), $this->lathe, $this->start, AccessAnswer::refused(AccessReason::PassNotValidHere), false],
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

        $this->assertEquals(AccessAnswer::passNotValidNow($opens), $this->pass($this->inner, $opens->modify('-1 second')));
        $this->assertTrue($this->pass($this->inner, $opens)->allowed, 'The window opens at its first moment.');
        $this->assertTrue($this->pass($this->inner, $closes->modify('-1 second'))->allowed);
        $this->assertEquals(AccessAnswer::passNotValidNow($second->modify('-600 seconds')), $this->pass($this->inner, $closes), 'It closes at its last moment, and the next meeting\'s window is said.');
        $this->assertTrue($this->pass($this->inner, $second)->allowed);
        $this->assertEquals(AccessAnswer::passNotValidNow(null), $this->pass($this->inner, $second->modify('+2 hours 1200 seconds')), 'After the last window none is left.');
    }

    public function test_a_moved_class_moves_its_window(): void
    {
        $moved = $this->start->modify('+3 days');
        $this->registrations->passes[self::PASS] = $this->registration();
        $this->assertTrue($this->pass($this->inner, $this->start)->allowed);

        $this->registrations->passes[self::PASS] = $this->registration(meetings: [new MeetingSpan($moved, $moved->modify('+2 hours'))]);

        $this->assertEquals(AccessAnswer::passNotValidNow($moved->modify('-900 seconds')), $this->pass($this->inner, $this->start));
        $this->assertTrue($this->pass($this->inner, $moved)->allowed);
    }

    public function test_a_suspension_and_a_place_out_of_service_come_before_the_pass(): void
    {
        $this->registrations->passes[self::PASS] = $this->registration(state: RegistrationState::Canceled);
        $this->standings->standing = Standing::Suspended;
        $this->assertSame([AccessReason::Suspended], $this->pass($this->inner, $this->start)->reasons);

        $this->standings->standing = null;
        $question = new AccessQuestion(new Person, $this->start, false, null, AccessCredentialType::ClassPass, self::PASS, $this->inner, $this->chainOf($this->inner));
        $this->assertSame([AccessReason::OutOfService], $this->decision->decide($question)->reasons);
        $this->assertSame([], $this->registrations->asked, 'Neither reads the registration.');
    }

    public function test_a_tool_in_use_refuses_a_pass_alone_after_out_of_service_and_before_its_registration(): void
    {
        $this->registrations->passes[self::PASS] = $this->registration(state: RegistrationState::Canceled);
        $this->standings->standing = null;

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
        $this->standings->standing = Standing::Lapsed;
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
        $this->standings->standing = Standing::Lapsed;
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
        $this->standings->standing = Standing::Good;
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
        $this->standings->standing = Standing::Lapsed;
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
        $this->standings->standing = Standing::Lapsed;
        $this->registrations->passes[self::PASS] = $this->registration(refunded: true);
        $this->registrations->confirmed = [$this->registration(refunded: true)];

        $this->assertEquals(AccessAnswer::registrationRefunded(), $this->pass($this->inner, $this->start), 'At a door.');
        $this->assertEquals(AccessAnswer::registrationRefunded(), $this->pass($this->lathe, $this->start), 'At a tool.');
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
        $this->standings->standing = Standing::Suspended;
        $this->assertSame([AccessReason::Suspended], $this->badge($this->inner, $this->start)->reasons);

        $this->standings->standing = Standing::Lapsed;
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
        $this->standings->standing = Standing::Good;
        $this->assertTrue($this->badge($this->inner, $this->start)->allowed);
        $this->assertSame([], $this->doors->asked, 'Not for a class that opens its outside doors, a tool, or a member in good standing.');

        $this->registrations->passes[self::PASS] = $this->registration(areas: [2]);
        $this->doors->outside = [2];
        $this->assertSame([AccessReason::InstructorNotPresent], $this->decision->decide(new AccessQuestion(new Person, $this->start, true, null, AccessCredentialType::ClassPass, self::PASS, $this->inner, $this->chainOf($this->inner)))->reasons, 'The question carries nothing of the door: the decider asks, and an outside door waits.');
        $this->assertSame([2], $this->doors->asked);
    }

    public function test_a_member_in_good_standing_is_let_in_with_no_registration_asked(): void
    {
        $this->standings->standing = Standing::Grace;

        $answer = $this->badge($this->elsewhere, $this->start);

        $this->assertSame([true, AccessNotice::PaymentOverdue], [$answer->allowed, $answer->notice]);
        $this->assertSame([], $this->registrations->asked);
    }

    /**
     * Ask about the pass at a place and a moment.
     *
     * @param  Tool|Area|null  $place  Where the reader is.
     * @param  \DateTimeImmutable  $at  The moment.
     * @param  bool  $outsideDoor  Whether the area is at an outside door, as the doors answer.
     */
    private function pass(Tool|Area|null $place, \DateTimeImmutable $at, bool $outsideDoor = false): AccessAnswer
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
    private function badge(Tool|Area|null $place, \DateTimeImmutable $at): AccessAnswer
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
     */
    private function registration(array $areas = [2], array $tools = [11 => false], int $before = 900, int $after = 900, bool $outsideWaits = true, ?array $meetings = null, RegistrationState $state = RegistrationState::Confirmed, bool $eventCanceled = false, bool $addressProven = true, bool $refunded = false, array $instructors = [], array $instructorCheckIns = []): RegistrationAccess
    {
        return new RegistrationAccess(1, $state, $eventCanceled, $refunded, $addressProven, new EventAccess($areas, $tools, $before, $after, $outsideWaits), $meetings ?? [new MeetingSpan($this->start, $this->start->modify('+2 hours'))], $instructors, $instructorCheckIns);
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
     * A place's chain as an asker reads it: an area and the outside area above it; null for a tool, which is
     * in no area, and for no place.
     *
     * @param  Tool|Area|null  $place  The place.
     */
    private function chainOf(Tool|Area|null $place): ?AreaChain
    {
        return $place instanceof Area ? AreaChain::of($place, [$this->outside->id => $this->outside]) : null;
    }

    /**
     * A tool with a row key, in no area.
     *
     * @param  int  $key  Its row key.
     */
    private function tool(int $key): Tool
    {
        $tool = new Tool;
        $tool->id = $key;

        return $tool;
    }
}
