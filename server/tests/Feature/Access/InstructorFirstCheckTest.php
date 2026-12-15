<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Permission;
use App\Enums\Sessions\SessionPlaceType;
use App\Models\Areas\Area as Place;
use App\Models\Badges\BadgeEnrollment;
use App\Models\Memberships\Plan;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Models\Registrations\CheckIn;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Models\Tools\Tool;
use App\Services\Badges\BadgeEnrollments;
use App\Services\Memberships\PlanService;
use App\Services\Programs\ProgramInstructors;
use App\Services\Programs\Programs;
use App\Services\Registrations\CheckIns;
use App\Services\Registrations\RegistrationAccessReader;
use App\Services\Registrations\RegistrationAddressConfirmations;
use App\Services\Registrations\SessionPasses;
use App\Services\Sessions\SessionInstructors;
use App\Services\Sessions\SessionRepository;
use App\Support\ActedBy;
use App\Support\Memberships\PlanChange;
use App\Support\Refusal;
use App\Support\Registrations\SessionPassText;
use App\Support\Sessions\BookedAreaInput;
use App\Support\Sessions\SessionAccess;
use App\Support\Sessions\SessionPlaceInput;
use App\Support\Sessions\SessionSchedule;
use Carbon\CarbonImmutable;
use Database\Fixtures\AccessCheckFixture;
use Database\Fixtures\CategoryFixture;
use Database\Fixtures\MembershipFixture;
use Database\Fixtures\PersonFixture;
use Database\Fixtures\ProgramFixture;
use Database\Fixtures\RegistrationFixture;
use Database\Fixtures\SessionFixture;
use Database\Fixtures\SignedAgreementFixture;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Areas\AreasTestCase;
use Tests\Support\Badges\PhoneKey;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * A place that waits for an instructor of the class, checked at a reader end to end, the clock stopped
 * (docs/design.md EVT-34, EVT-36, EVT-9, ACC-13): an outside door set to wait refuses a pass and a
 * member's registration, a member's whose plan does not cover the door among them,
 * `instructorNotPresent` until an instructor of the class is let in, inside the window, at that door or at
 * an area inside it, and not for an instructor of another class, a scan of theirs refused, an ask, a scan
 * before the window opened, one at another building's door, or one of a person no longer named on the
 * class; a tool set to wait opens once an instructor of the session started a session on it inside the
 * window, ended or not, or checked the person in inside its window, and not for a session on another
 * tool, a check-in made days ahead, a row waiting to sign, or a
 * check-in by a key, by an admin who does not teach the class, or by a person since taken off it; a
 * member's registration asks the address at a door as a pass does, the address's reason before the
 * instructor's; and the statements of the check and of the reader stay the same with one registration that
 * waits at the door and with five.
 */
final class InstructorFirstCheckTest extends AreasTestCase
{
    /** @var list<string> The statements the test has seen, as they were sent. */
    private array $statements = [];

    /** @var array<int, array{0: PhoneKey, 1: BadgeEnrollment}> Each person's phone and its enrollment, by the person's row key. */
    private array $phones = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->forgetInstance(BadgeEnrollments::class);
        DB::listen(function (QueryExecuted $query): void {
            $this->statements[] = $query->sql;
        });
    }

    public function test_an_outside_door_that_waits_opens_once_an_instructor_of_the_class_is_let_in_there_inside_the_window(): void
    {
        $this->travelTo(CarbonImmutable::now()->utc()->startOfDay()->addDay()->addHours(12));
        $admin = $this->admin(self::everyPermissionOf([Area::Access]));
        $outside = $this->area($admin['headers']);
        $inner = $this->area($admin['headers'], $outside);
        $atOutside = $this->readerAt($admin['headers'], 'area', $outside);
        $atInner = $this->readerAt($admin['headers'], 'area', $inner);
        $otherBuilding = $this->area($admin['headers']);
        $atOther = $this->readerAt($admin['headers'], 'area', $otherBuilding);
        $access = new SessionAccess([$this->areaKey($outside)], [], 900, 900, true);
        $start = CarbonImmutable::now()->utc()->addHours(3)->startOfMinute();
        $sessions = [];
        foreach (['at the door', 'inside it', 'refused', 'asked', 'too early', 'another building', 'no longer named', 'not waiting'] as $case) {
            $sessions[$case] = $this->classWithPass($case === 'not waiting' ? new SessionAccess([$this->areaKey($outside)], [], 900, 900, false) : $access, $start);
            $sessions[$case]['teacher'] = $this->teacher($sessions[$case]['event'], $case === 'refused' ? $this->app->make(AccessCheckFixture::class)->lapsed() : null);
        }
        $member = $this->memberRegistered($sessions['at the door']['event']);
        $elsewhere = $this->memberRegistered($sessions['at the door']['event'], $this->memberOf($otherBuilding));
        $replacement = $this->teacherOnProgram($sessions['no longer named']['event'], $this->app->make(AccessCheckFixture::class)->inGoodStanding());

        $this->travelTo($start->subMinutes(20));
        $this->assertTrue($this->scan($this->badgeOf($sessions['too early']['teacher']), $atOutside['key'])->json('allowed'), 'Let in before the window opened.');
        $this->travelTo($start);
        $this->assertSame('instructorNotPresent', $this->scan($sessions['at the door']['text'], $atOutside['key'])->json('reason'), 'Nobody of the class is in.');
        $this->assertSame('instructorNotPresent', $this->scan($this->badgeOf($member), $atOutside['key'])->json('reason'), 'A member\'s registration waits as a pass does.');
        $this->assertSame('instructorNotPresent', $this->scan($this->badgeOf($elsewhere), $atOutside['key'])->json('reason'), 'So does that of a member in good standing whose plan does not cover the door.');
        $this->assertTrue($this->scan($this->badgeOf($sessions['at the door']['teacher']), $atOutside['key'])->json('allowed'));
        $this->assertTrue($this->scan($this->badgeOf($sessions['inside it']['teacher']), $atInner['key'])->json('allowed'));
        $this->assertFalse($this->scan($this->badgeOf($sessions['refused']['teacher']), $atOutside['key'])->json('allowed'));
        $this->ask($this->badgeOf($sessions['asked']['teacher']), $atOutside['key'])->assertJsonPath('allowed', true);
        $this->assertTrue($this->scan($this->badgeOf($sessions['another building']['teacher']), $atOther['key'])->json('allowed'));
        $this->assertTrue($this->scan($this->badgeOf($sessions['no longer named']['teacher']), $atOutside['key'])->json('allowed'));
        $this->assertTrue($this->app->make(SessionInstructors::class)->set($sessions['no longer named']['event'], [$replacement]));
        $this->travel(2)->seconds();

        $reasons = array_map(fn (array $session): mixed => $this->scan($session['text'], $atOutside['key'])->json('allowed') === true ? 'allowed' : 'instructorNotPresent', $sessions);
        $this->assertSame([
            'at the door' => 'allowed',
            'inside it' => 'allowed',
            'refused' => 'instructorNotPresent',
            'asked' => 'instructorNotPresent',
            'too early' => 'instructorNotPresent',
            'another building' => 'instructorNotPresent',
            'no longer named' => 'instructorNotPresent',
            'not waiting' => 'allowed',
        ], self::withoutTags($reasons), 'Only an instructor named on the class now, let in inside the window at the door or inside it, opens the door; a class set not to wait opens without one.');
        $this->assertTrue($this->scan($this->badgeOf($member), $atOutside['key'])->json('allowed'), 'The member\'s badge reads the same rule.');
        $this->assertTrue($this->scan($this->badgeOf($elsewhere), $atOutside['key'])->json('allowed'), 'The registration lets in where the plan does not.');
    }

    public function test_an_outside_door_held_for_a_part_waits_for_an_instructor_let_in_inside_that_part_s_window(): void
    {
        $this->travelTo(CarbonImmutable::now()->utc()->startOfDay()->addDay()->addHours(12));
        $admin = $this->admin(self::everyPermissionOf([Area::Access]));
        $shop = $this->area($admin['headers']);
        $atShop = $this->readerAt($admin['headers'], 'area', $shop);
        $start = CarbonImmutable::now()->utc()->addHours(3)->startOfMinute();
        $session = $this->classWithPass(new SessionAccess([$this->areaKey($shop)], [], 900, 900, true), $start);
        $teacher = $this->teacher($session['event']);
        // The class books the shop, the outside door, for its second hour alone (EVT-25).
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(SessionRepository::class)->schedule($session['event'], new SessionSchedule(null, null, [
            new BookedAreaInput($shop, $start->addHour()->toDateTimeImmutable(), $start->addHours(2)->toDateTimeImmutable()),
        ], new SessionPlaceInput(SessionPlaceType::Area), 'Held in the shop for its second hour.')));

        $this->travelTo($start->addMinutes(10));
        $this->assertTrue($this->scan($this->badgeOf($teacher), $atShop['key'])->json('allowed'), 'The instructor is let in before the part\'s window opens.');
        $this->assertSame('passNotValidNow', $this->scan($session['text'], $atShop['key'])->json('reason'), 'The door is shut to the pass outside its part.');
        $this->travelTo($start->addMinutes(50));
        $this->assertSame('instructorNotPresent', $this->scan($session['text'], $atShop['key'])->json('reason'), 'Let in before the part\'s window opened does not count.');
        $this->assertTrue($this->scan($this->badgeOf($teacher), $atShop['key'])->json('allowed'));
        $this->travel(2)->seconds();
        $this->assertTrue($this->scan($session['text'], $atShop['key'])->json('allowed'), 'Let in inside the part\'s window.');
    }

    public function test_a_tool_that_waits_opens_once_an_instructor_of_the_class_starts_a_session_on_it_or_checks_the_person_in(): void
    {
        $this->travelTo(CarbonImmutable::now()->utc()->startOfDay()->addDay()->addHours(12));
        $admin = $this->admin(self::everyPermissionOf([Area::Access]));
        $room = $this->area($admin['headers']);
        $tool = $this->tool($admin['headers'], $room);
        $atTool = $this->readerAt($admin['headers'], 'tool', $tool);
        $atOtherTool = $this->readerAt($admin['headers'], 'tool', $this->tool($admin['headers'], $room));
        // An agreement the classes held elsewhere ask, listed on an area at the top apart from the room, so the tool asks nothing of it.
        $signed = $this->app->make(SignedAgreementFixture::class);
        $apart = $this->stored(Place::class)->where('public_id', $this->area($admin['headers']))->firstOrFail();
        $start = CarbonImmutable::now()->utc()->addHours(3)->startOfMinute();
        $waits = new SessionAccess([], [$this->toolKey($tool) => true], 900, 900, false);
        $sessions = [];
        foreach (['a session', 'checked in', 'checked in early', 'by an admin', 'by a key', 'by one taken off', 'not waiting'] as $case) {
            $sessions[$case] = $this->classWithPass($case === 'not waiting' ? new SessionAccess([], [$this->toolKey($tool) => false], 900, 900, false) : $waits, $start);
            $sessions[$case]['teacher'] = $this->teacher($sessions[$case]['event']);
        }
        $signed->requireOn($apart, $signed->agreement());
        // Every class asks it, so the people registered so far sign it.
        foreach ($sessions as $session) {
            $signed->current($this->stored(Person::class)->whereKey($session['registration']->person_id)->firstOrFail());
        }
        $sessions['waiting to sign'] = $this->classWithPass($waits, $start, signs: false);
        $sessions['waiting to sign']['teacher'] = $this->teacher($sessions['waiting to sign']['event']);
        $member = $this->memberRegistered($sessions['a session']['event']);
        $key = KeysAlone::make($this->app, $this->app->make(PersonFixture::class), [Permission::EventsCheckInSignatureRequestCreate, Permission::EventsCheckInTabletCreate, Permission::EventsCheckInTabletDelete, Permission::EventsCheckInTabletView, Permission::EventsCheckInCreate, Permission::EventsRegistrationSearchView])->key;
        $replacement = $this->teacherOnProgram($sessions['by one taken off']['event'], $this->app->make(AccessCheckFixture::class)->inGoodStanding());

        $this->travelTo($start->subDays(2));
        $this->checkIn($sessions['checked in early'], ActedBy::person($sessions['checked in early']['teacher']), allowEarly: true);
        $this->travelTo($start);
        $this->assertSame('instructorNotPresent', $this->scan($sessions['a session']['text'], $atTool['key'])->json('reason'));
        $this->assertSame('instructorNotPresent', $this->scan($this->badgeOf($member), $atTool['key'])->json('reason'));
        $this->assertTrue($this->scan($this->badgeOf($sessions['a session']['teacher']), $atOtherTool['key'])->json('allowed'));
        $this->assertSame('instructorNotPresent', $this->scan($sessions['a session']['text'], $atTool['key'])->json('reason'), 'A session on another tool does not count.');
        // A badge's code is used once, so the next code is of a later second.
        $this->travel(2)->seconds();
        $this->assertTrue($this->scan($this->badgeOf($sessions['a session']['teacher']), $atTool['key'])->json('allowed'), 'The instructor starts a session, which the scan ends.');
        $this->checkIn($sessions['checked in'], ActedBy::person($sessions['checked in']['teacher']));
        $this->checkIn($sessions['by an admin'], ActedBy::person($this->app->make(PersonFixture::class)->person()));
        $this->checkIn($sessions['by a key'], ActedBy::key($key));
        $this->checkIn($sessions['by one taken off'], ActedBy::person($sessions['by one taken off']['teacher']));
        $this->assertTrue($this->app->make(SessionInstructors::class)->set($sessions['by one taken off']['event'], [$replacement]));
        $waiting = $this->checkIn($sessions['waiting to sign'], ActedBy::person($sessions['waiting to sign']['teacher']));
        $this->assertNull($waiting->checked_in_at, 'The person has arrived and waits to sign.');
        $signed->requireOn($apart);

        $reasons = array_map(fn (array $session): mixed => $this->scan($session['text'], $atTool['key'])->json('allowed') === true ? 'allowed' : 'instructorNotPresent', $sessions);
        $this->assertSame([
            'a session' => 'allowed',
            'checked in' => 'allowed',
            'checked in early' => 'instructorNotPresent',
            'by an admin' => 'instructorNotPresent',
            'by a key' => 'instructorNotPresent',
            'by one taken off' => 'instructorNotPresent',
            'not waiting' => 'allowed',
            'waiting to sign' => 'instructorNotPresent',
        ], self::withoutTags($reasons), 'The session, ended, opens the tool, and so does a check-in an instructor made inside the window, and not one made days ahead; a tool set not to wait opens on the pass alone.');
        $this->travel(2)->seconds();
        $this->assertTrue($this->scan($this->badgeOf($member), $atTool['key'])->json('allowed'), 'The member\'s badge reads the same rule.');
    }

    public function test_a_members_registration_asks_the_address_at_a_door_and_says_it_before_the_instructor(): void
    {
        $admin = $this->admin(self::everyPermissionOf([Area::Access]));
        $door = $this->area($admin['headers']);
        $tool = $this->tool($admin['headers'], $door);
        $atDoor = $this->readerAt($admin['headers'], 'area', $door);
        $atTool = $this->readerAt($admin['headers'], 'tool', $tool);
        $start = CarbonImmutable::now()->utc()->addHours(3)->startOfMinute();
        $open = new SessionAccess([$this->areaKey($door)], [$this->toolKey($tool) => false], 900, 900, false);
        $checks = $this->app->make(AccessCheckFixture::class);
        $byAdmin = $checks->lapsed();
        $registration = $this->classWithPass($open, $start, $byAdmin, proven: false)['registration'];
        $themselves = $checks->lapsed();
        $this->app->make(RegistrationFixture::class)->registered($this->classWithPass($open, $start)['event'], $themselves);
        $both = $checks->lapsed();
        $this->classWithPass($open, $start, $both, proven: false);
        $this->classWithPass(new SessionAccess([$this->areaKey($door)], [], 900, 900, true), $start, $both);
        $waits = $checks->lapsed();
        $this->classWithPass(new SessionAccess([$this->areaKey($door)], [], 900, 900, true), $start, $waits);

        $this->travelTo($start);
        $refused = $this->scan($this->badgeOf($byAdmin), $atDoor['key']);
        $this->assertSame(['addressNotConfirmed', 'Email not confirmed'], [$refused->json('reason'), $refused->json('line1')], 'An admin\'s registration proves no address.');
        $this->travel(2)->seconds();
        $this->assertTrue($this->scan($this->badgeOf($byAdmin), $atTool['key'])->json('allowed'), 'A tool asks nothing of the address.');
        $this->assertTrue($this->scan($this->badgeOf($themselves), $atDoor['key'])->json('allowed'), 'Registered themself signed in, the address is proven.');
        $this->assertSame('addressNotConfirmed', $this->scan($this->badgeOf($both), $atDoor['key'])->json('reason'), 'The address is said before the instructor.');
        $this->assertSame('instructorNotPresent', $this->scan($this->badgeOf($waits), $atDoor['key'])->json('reason'));
        $this->app->make(RegistrationAddressConfirmations::class)->press($registration);
        $this->travel(2)->seconds();
        $this->assertTrue($this->scan($this->badgeOf($byAdmin), $atDoor['key'])->json('allowed'), 'The press proves it.');
    }

    public function test_the_statements_of_the_check_and_of_the_reader_stay_the_same_with_one_registration_and_with_many(): void
    {
        $admin = $this->admin(self::everyPermissionOf([Area::Access]));
        $outside = $this->area($admin['headers']);
        $atOutside = $this->readerAt($admin['headers'], 'area', $outside);
        $start = CarbonImmutable::now()->utc()->addHours(3)->startOfMinute();
        $member = $this->app->make(AccessCheckFixture::class)->lapsed();
        $first = $this->classWithPass(new SessionAccess([$this->areaKey($outside)], [], 900, 900, true), $start, $member);
        $this->teacher($first['event']);
        $reader = $this->app->make(RegistrationAccessReader::class);

        $this->travelTo($start);
        // The first check of a reader and of a badge writes what later ones only read, so one is made before any is counted.
        $this->scan($this->badgeOf($member), $atOutside['key']);
        $this->travel(2)->seconds();
        [$alone, $readAlone] = $this->countedCheck($member, $atOutside['key']);
        $this->travelBack();
        foreach (range(1, 4) as $more) {
            $other = $this->classWithPass(new SessionAccess([$this->areaKey($outside)], [], 900, 900, true), $start->addMinutes($more), $member);
            $this->teacher($other['event']);
        }
        $this->travelTo($start->addSeconds(4));
        [$many, $readMany] = $this->countedCheck($member, $atOutside['key']);
        $this->statements = [];
        $this->assertCount(5, $reader->listConfirmed($member, CarbonImmutable::now()->toDateTimeImmutable()));

        $this->assertSame($alone, $many, 'The check takes the same statements for one registration that waits at the door and for five, each with its own instructor: one read of who was there for all of them.');
        $this->assertSame([$readAlone, $readAlone], [$readMany, count($this->statements)], 'The reader takes the same statements for one registration and for five.');
    }

    /**
     * Scan a member's badge at a reader, counting every statement of the check and those of its read of the
     * person's registrations alone.
     *
     * @param  Person  $member  The member.
     * @param  string  $key  The reader's key.
     * @return array{0: int, 1: int} The statements of the whole check, and of the registrations' read.
     */
    private function countedCheck(Person $member, string $key): array
    {
        $code = $this->badgeOf($member);
        $this->statements = [];
        $this->assertSame('instructorNotPresent', $this->scan($code, $key)->json('reason'));
        $all = count($this->statements);
        $this->statements = [];
        $this->app->make(RegistrationAccessReader::class)->listConfirmed($member, CarbonImmutable::now()->toDateTimeImmutable());

        return [$all, count($this->statements)];
    }

    /**
     * A class made through the events part, held elsewhere, free, two hours long, given its access,
     * and a person registered for it by an admin, current in every agreement asked unless told
     * otherwise; a nonmember is given a pass of a text of this test's own.
     *
     * @param  SessionAccess  $access  What its registrations open.
     * @param  CarbonImmutable  $start  Its start.
     * @param  ?Person  $person  Who is registered; a new nonmember where none is given.
     * @param  bool  $proven  Whether the registration's address is then proven, as the press of its button proves it.
     * @param  bool  $signs  Whether the person registered is made current in the agreements the areas at the top list.
     * @return array{event: Session, registration: Registration, text: string} The pass's text is empty for a member's.
     */
    private function classWithPass(SessionAccess $access, CarbonImmutable $start, ?Person $person = null, bool $proven = true, bool $signs = true): array
    {
        $program = $this->app->make(ProgramFixture::class)->withTwoPrices(0, 0, 0, 8);
        $programId = ($this->app->make(Programs::class)->find($program->public_id) ?? throw new \LogicException('The program is on record.'))->id;
        $session = $this->app->make(SessionFixture::class)->event('Sample class', [$this->app->make(CategoryFixture::class)->category()], new SessionPlaceInput(SessionPlaceType::Elsewhere, words: 'Sample bench'), $start->toDateTimeImmutable(), ['programId' => $programId]);
        $this->assertInstanceOf(Session::class, $this->app->make(SessionRepository::class)->setAccess($session, $access));
        $people = $this->app->make(PersonFixture::class);
        $registrant = $person ?? $people->person();
        if ($signs) {
            $this->app->make(SignedAgreementFixture::class)->current($registrant);
        }
        $registration = $this->app->make(RegistrationFixture::class)->byAdmin($session, $registrant, $people->person());
        if ($proven) {
            $this->app->make(RegistrationAddressConfirmations::class)->press($registration);
        }
        if (! SessionPasses::isFor($registration)) {
            return ['event' => $session, 'registration' => $registration, 'text' => ''];
        }
        $text = SessionPassText::parse('mhp_'.substr($this->ids->next()->value.$this->ids->next()->value, 0, 43)) ?? throw new \LogicException('The text has the shape of a pass.');
        $this->app->make(SessionPasses::class)->issueKnown($registration, $text);

        return ['event' => $session, 'registration' => $registration, 'text' => $text->text()];
    }

    /**
     * A member registered for a class by an admin with the address proven: one whose membership has lapsed
     * unless another is given.
     *
     * @param  Session  $session  The class.
     * @param  ?Person  $member  Who; a new member whose membership has lapsed where none is given.
     */
    private function memberRegistered(Session $session, ?Person $member = null): Person
    {
        $member ??= $this->app->make(AccessCheckFixture::class)->lapsed();
        $people = $this->app->make(PersonFixture::class);
        $this->app->make(SignedAgreementFixture::class)->current($member);
        $this->app->make(RegistrationAddressConfirmations::class)->press($this->app->make(RegistrationFixture::class)->byAdmin($session, $member, $people->person()));

        return $member;
    }

    /**
     * A member in good standing whose plan grants one area alone.
     *
     * @param  string  $areaId  The area.
     */
    private function memberOf(string $areaId): Person
    {
        $memberships = $this->app->make(MembershipFixture::class);
        $plan = $memberships->plan();
        $this->assertInstanceOf(Plan::class, $this->app->make(PlanService::class)->change($plan, new PlanChange(areaIds: [$areaId])));
        $member = $this->app->make(PersonFixture::class)->person();
        $memberships->inGoodStanding($plan, $member);

        return $member;
    }

    /**
     * The only instructor of a class, put on its program's list first: a member in good standing unless
     * another person is given.
     *
     * @param  Session  $session  The class.
     * @param  ?Person  $person  Who teaches it.
     */
    private function teacher(Session $session, ?Person $person = null): Person
    {
        $person = $this->teacherOnProgram($session, $person ?? $this->app->make(AccessCheckFixture::class)->inGoodStanding());
        $this->assertTrue($this->app->make(SessionInstructors::class)->set($session, [$person]));

        return $person;
    }

    /**
     * Put a person on the list of instructors of a class's program.
     *
     * @param  Session  $session  The class.
     * @param  Person  $person  The person.
     */
    private function teacherOnProgram(Session $session, Person $person): Person
    {
        $this->assertTrue($this->app->make(ProgramInstructors::class)->add(null, $this->stored(Program::class)->whereKey($session->program_id)->sole(), $person));

        return $person;
    }

    /**
     * Check a session's registration in, through the check-ins' own service.
     *
     * @param  array{event: Session, registration: Registration, text: string}  $session  The class.
     * @param  ActedBy  $by  Who checks them in.
     * @param  bool  $allowEarly  Whether a check-in earlier than the organization's minutes before the class is taken.
     */
    private function checkIn(array $session, ActedBy $by, bool $allowEarly = false): CheckIn
    {
        $checkIn = $this->app->make(CheckIns::class)->checkIn($session['event'], $session['registration'], false, true, $by, allowEarly: $allowEarly);
        $this->assertInstanceOf(CheckIn::class, $checkIn);

        return $checkIn;
    }

    /**
     * A reader added, set up and located at a tool or an area through the operations.
     *
     * @param  array<string, string>  $as  The admin's headers.
     * @param  string  $type  `tool` or `area`.
     * @param  string  $placeId  The place.
     * @return array{id: string, key: string}
     */
    private function readerAt(array $as, string $type, string $placeId): array
    {
        $reader = $this->reader($as);
        $this->locate($as, $reader['id'], $type, $placeId)->assertStatus(200);

        return $reader;
    }

    /**
     * The row key of an area, by its id.
     *
     * @param  string  $areaId  The area's id.
     */
    private function areaKey(string $areaId): int
    {
        return $this->stored(Place::class)->where('public_id', $areaId)->firstOrFail()->id;
    }

    /**
     * The row key of a tool, by its id.
     *
     * @param  string  $toolId  The tool's id.
     */
    private function toolKey(string $toolId): int
    {
        return $this->stored(Tool::class)->where('public_id', $toolId)->firstOrFail()->id;
    }

    /**
     * A fresh code of a person's badge, their phone enrolled the first time it is asked.
     *
     * @param  Person  $person  Whose it is.
     */
    private function badgeOf(Person $person): string
    {
        if (! isset($this->phones[$person->id])) {
            // A phone is enrolled at the real time, so that a later test of the run that revokes every phone then does not meet one made ahead of it.
            $moved = CarbonImmutable::now();
            $this->travelBack();
            $phone = PhoneKey::make();
            $enrollment = $this->app->make(BadgeEnrollments::class)->enroll($person, $phone->publicKey(), 'Sample phone');
            $this->travelTo($moved);
            $this->assertInstanceOf(BadgeEnrollment::class, $enrollment);
            $this->phones[$person->id] = [$phone, $enrollment];
        }
        [$phone, $enrollment] = $this->phones[$person->id];

        return $phone->code($person->public_id, $enrollment->public_id, CarbonImmutable::now()->getTimestamp() - 1);
    }

    /**
     * Check a text with start, as a reader does, ending any session it opens.
     *
     * @param  string  $text  What was scanned.
     * @param  string  $key  The reader's key.
     * @return TestResponse<Response>
     */
    private function scan(string $text, string $key): TestResponse
    {
        $response = $this->callOperation('POST', '/api/v1/access/check', ['credential' => $text, 'action' => 'start'], $this->withKey($key))->assertStatus(200);
        if ($response->json('sessionId') !== '') {
            $this->callOperationFromRead('POST', '/api/v1/toolSessions/'.$response->json('sessionId').'/end', [], $this->withKey($key))->assertStatus(204);
        }

        return $response;
    }

    /**
     * Check a text with ask, which acts on nothing.
     *
     * @param  string  $text  What was scanned.
     * @param  string  $key  The reader's key.
     * @return TestResponse<Response>
     */
    private function ask(string $text, string $key): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/access/check', ['credential' => $text, 'action' => 'ask'], $this->withKey($key))->assertStatus(200);
    }
}
