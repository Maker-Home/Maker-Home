<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Enums\Access\AccessAction;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Access\AccessReason;
use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Permission;
use App\Enums\Events\EventPlaceType;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Integrations\PluginState;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Http\Requests\Access\ListAccessRecordsRequest;
use App\Http\Requests\Registrations\ListEventAccessRecordsRequest;
use App\Models\Access\AccessRecord;
use App\Models\Areas\Area as Place;
use App\Models\Badges\BadgeEnrollment;
use App\Models\Documents\Document;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\Hardware\Hardware;
use App\Models\Imports\ImportLink;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\Integrations\PluginRecord;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\Payment;
use App\Models\Ledger\Refund;
use App\Models\People\Person;
use App\Models\Registrations\ClassPass;
use App\Models\Registrations\Registration;
use App\Models\Tools\Tool;
use App\Services\Access\BuildingRoster;
use App\Services\Badges\BadgeEnrollments;
use App\Services\Courses\Courses;
use App\Services\Documents\DocumentRepository;
use App\Services\Events\EventDays;
use App\Services\Events\EventRepository;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Ledger\Ledger;
use App\Services\Memberships\MembershipDays;
use App\Services\Registrations\ClassPasses;
use App\Services\Registrations\RegistrationAddressConfirmations;
use App\Services\Settings\StoredSettings;
use App\Support\Access\AccessSettings;
use App\Support\Access\RosterEntry;
use App\Support\ActedBy;
use App\Support\Documents\DocumentChange;
use App\Support\Events\EventAccess;
use App\Support\Events\EventPlaceInput;
use App\Support\Events\EventSchedule;
use App\Support\Events\MeetingAreaInput;
use App\Support\Events\MeetingInput;
use App\Support\Events\SeatsTaken;
use App\Support\Memberships\Money;
use App\Support\PeopleSets\PeopleSetChoice;
use App\Support\Refusal;
use App\Support\Registrations\ClassPassText;
use Carbon\CarbonImmutable;
use Database\Fixtures\AccessCheckFixture;
use Database\Fixtures\CourseFixture;
use Database\Fixtures\EventCategoryFixture;
use Database\Fixtures\EventFixture;
use Database\Fixtures\LedgerFixture;
use Database\Fixtures\MembershipFixture;
use Database\Fixtures\PersonFixture;
use Database\Fixtures\RegistrationFixture;
use Database\Fixtures\SettingFixture;
use Database\Fixtures\SignedAgreementFixture;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Feature\Areas\AreasTestCase;
use Tests\Support\Badges\PhoneKey;
use Tests\Support\MemoryLogger;
use Tests\Support\TableText;

/**
 * The class pass checked at a reader, end to end (docs/design.md EVT-33 to EVT-37, ACC-2, ACC-4, ACC-13,
 * SEC-10, SEC-36): a pass opens the area and the tool its class names inside the window, and reads "Not
 * valid here" elsewhere and "Not valid yet" with when the window opens before it; each check is recorded
 * with the pass, and the event's access record lists them with their registration; a moved class moves
 * the window, and a canceled seat or class stops the pass with nothing revoked; a registration refunded
 * whole on its payments stops its pass and its member's badge, while a part refund stops neither, and
 * its seat stays; an outside door is the way
 * into the outermost area with a reader; a door waits for a proven address, which no admin's act gives;
 * the event's record shows no more than its registrations and asks a recent reauthentication; a member
 * registered for the class comes in by their own badge; the pass's text is in no record, log or answer; an ask by
 * the pass answers what a start answers and stays off the event's record; and any text costs the same work.
 */
final class ClassPassCheckTest extends AreasTestCase
{
    private MemoryLogger $log;

    /** @var list<string> The statements the test has seen, as they were sent. */
    private array $statements = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->log = new MemoryLogger;
        $this->swap(LoggerInterface::class, $this->log);
        $this->app->forgetInstance(BadgeEnrollments::class);
        DB::listen(function (QueryExecuted $query): void {
            $this->statements[] = $query->sql;
        });
    }

    public function test_a_pass_opens_what_its_class_names_inside_its_window_and_each_check_is_on_the_events_record(): void
    {
        // The test begins at the next noon, so the window's opening and the scan before it fall on one day whatever hour the test is run at: a reader names the day only where it is another one.
        $this->travelTo(CarbonImmutable::now()->utc()->startOfDay()->addDay()->addHours(12));
        $admin = $this->admin([...self::everyPermissionOf([Area::Access, Area::Events]), Permission::MembersPersonView]);
        [, $inner] = $this->chain($admin['headers'], 2);
        $other = $this->area($admin['headers']);
        $toolId = $this->tool($admin['headers'], $inner);
        $atDoor = $this->readerAt($admin['headers'], 'area', $inner);
        $atTool = $this->readerAt($admin['headers'], 'tool', $toolId);
        $atOther = $this->readerAt($admin['headers'], 'area', $other);
        $start = CarbonImmutable::now()->utc()->addHours(3)->startOfMinute();
        [$event, $registration, $text] = $this->classWithPass(new EventAccess([$this->areaKey($inner)], [$this->toolKey($toolId) => false], 900, 900, false), $start);
        $person = $this->personOf($registration);
        [$otherEvent] = $this->classWithPass(new EventAccess([$this->areaKey($inner)], [], 900, 900, true), $start);

        $this->travelTo($start->subMinutes(20));
        $early = $this->scan($text, $atDoor['key']);
        $opens = $this->app->make(EventDays::class)->local($start->subMinutes(15)->toDateTimeImmutable());
        $this->assertSame(['allowed' => false, 'reason' => 'passNotValidNow', 'line1' => 'Not valid yet', 'line2' => 'From '.$opens->format('g:i a'), 'sessionId' => '', 'seconds' => 0, 'missingAgreements' => []], ApiTestCase::withoutTags($early->json()));
        $this->travelTo($start->subMinutes(15));
        $this->assertSame([true, 'Go ahead'], [$this->scan($text, $atDoor['key'])->json('allowed'), $this->scan($text, $atTool['key'])->json('line2')], 'The window opens at its first moment, at the door and at the tool, and the pass works again.');
        $this->assertSame(['Not valid here', 'Ask your instructor'], [$this->scan($text, $atOther['key'])->json('line1'), $this->scan($text, $atOther['key'])->json('line2')]);
        $this->travelTo($start->addHours(2)->addMinutes(15)->subSecond());
        $this->assertTrue($this->scan($text, $atTool['key'])->json('allowed'));
        $this->travelTo($start->addHours(2)->addMinutes(15));
        $this->assertSame(['Pass has ended', 'The class is over'], [$this->scan($text, $atDoor['key'])->json('line1'), $this->scan($text, $atDoor['key'])->json('line2')], 'It closes at its last moment.');

        $records = $this->stored(AccessRecord::class)->where('person_id', $person->id)->orderBy('id')->get()->all();
        $this->assertCount(8, $records);
        $pass = $this->stored(ClassPass::class)->where('event_registration_id', $registration->id)->firstOrFail();
        foreach ($records as $record) {
            $this->assertSame([AccessCredentialType::ClassPass, $pass->id], [$record->credential_type, $record->class_pass_id]);
        }

        $this->travelBack();
        $list = $this->eventRecords($event, '', $admin['headers']);
        $this->assertSame(200, $list->getStatusCode(), (string) $list->getContent());
        $this->assertRespondsAsDeclared($list);
        $items = $list->json('items');
        $this->assertIsArray($items);
        $this->assertCount(8, $items);
        $this->assertSame(array_reverse(array_map(static fn (AccessRecord $record): string => $record->public_id, $records)), array_column($items, 'id'), 'Newest first.');
        $this->assertSame([$registration->public_id], array_values(array_unique(array_column($items, 'eventRegistrationId'))));
        $this->assertSame([$person->public_id, 'classPass'], [$items[0]['person']['id'], $items[0]['credentialType']]);
        $this->assertCount(3, $this->eventRecords($event, 'allowed=true', $admin['headers'])->json('items'));
        $this->assertCount(5, $this->eventRecords($event, 'allowed=false', $admin['headers'])->json('items'));
        $this->assertSame([], $this->eventRecords($otherEvent, '', $admin['headers'])->json('items'), 'Another class lists none of them.');
        $limited = $this->eventRecords($event, 'limit=2', $admin['headers']);
        $cursor = $limited->json('nextCursor');
        $this->assertIsString($cursor);
        $this->assertSame(array_column($items, 'id')[2], $this->eventRecords($event, 'limit=2&cursor='.urlencode($cursor), $admin['headers'])->json('items.0.id'));
        $whole = $this->callOperation('GET', '/api/v1/accessRecords?personId='.$person->public_id, headers: $admin['headers'])->assertStatus(200);
        $this->assertSame($registration->public_id, $whole->json('items.0.eventRegistrationId'), 'The access record gives the registration as well.');

        $this->assertStringNotContainsString($text, (string) $list->getContent().$whole->getContent());
        $this->assertFalse(TableText::anyHolds(['access_records', 'audit_entries', 'jobs', 'class_passes'], $text), 'The pass is in no record, audit entry or job.');
        $this->assertStringNotContainsString($text, json_encode($this->log->entries(), JSON_THROW_ON_ERROR));
        $this->assertSame(1, $this->stored(ClassPass::class)->where('event_registration_id', $registration->id)->count(), 'Using a pass writes nothing but the record.');
    }

    public function test_an_ask_by_a_pass_answers_what_a_start_answers_and_stays_off_the_events_record(): void
    {
        $this->travelTo(CarbonImmutable::now()->utc()->startOfDay()->addDay()->addHours(12));
        $admin = $this->admin([...self::everyPermissionOf([Area::Access, Area::Events]), Permission::MembersPersonView]);
        [, $inner] = $this->chain($admin['headers'], 2);
        $atDoor = $this->readerAt($admin['headers'], 'area', $inner);
        $atOther = $this->readerAt($admin['headers'], 'area', $this->area($admin['headers']));
        $start = CarbonImmutable::now()->utc()->addHours(3)->startOfMinute();
        [$event, $registration, $text] = $this->classWithPass(new EventAccess([$this->areaKey($inner)], [], 900, 900, false), $start);

        $reasons = [];
        foreach ([[$start->subMinutes(20), $atDoor], [$start->subMinutes(15), $atDoor], [$start->subMinutes(15), $atOther]] as [$at, $reader]) {
            $this->travelTo($at);
            $asked = $this->callOperation('POST', '/api/v1/access/check', ['credential' => $text, 'action' => 'ask'], $this->withKey($reader['key']))->assertStatus(200);
            $started = $this->scan($text, $reader['key']);
            $this->assertSame(ApiTestCase::withoutTags($started->json()), ApiTestCase::withoutTags($asked->json()));
            $reasons[] = $asked->json('reason');
        }

        $this->assertSame(['passNotValidNow', '', 'passNotValidHere'], $reasons);
        $this->travelBack();
        $asks = $this->stored(AccessRecord::class)->where('person_id', $this->personOf($registration)->id)->where('action', AccessAction::Ask->value)->get()->all();
        $this->assertCount(3, $asks);
        $this->assertSame(['classPass'], array_values(array_unique(array_map(static fn (AccessRecord $record): ?string => $record->credential_type?->value, $asks))), 'An ask names the pass as a start does.');
        $this->assertCount(3, (array) $this->eventRecords($event, '', $admin['headers'])->assertStatus(200)->json('items'), 'The event\'s record lists the starts alone.');
    }

    public function test_a_nonmember_who_came_in_on_a_pass_is_on_the_roster_of_who_is_in_the_building_like_anyone(): void
    {
        $admin = $this->admin([...self::everyPermissionOf([Area::Access, Area::Events]), Permission::MembersPersonView]);
        [$top, $inner] = $this->chain($admin['headers'], 2);
        $atDoor = $this->readerAt($admin['headers'], 'area', $inner);
        $start = CarbonImmutable::now()->utc()->addHours(3)->startOfMinute();
        [, $registration, $text] = $this->classWithPass(new EventAccess([$this->areaKey($inner)], [], 900, 900, false), $start);
        $person = $this->personOf($registration);
        $this->travelTo($start->subMinutes(10));

        $this->assertTrue($this->scan($text, $atDoor['key'])->json('allowed'));

        $roster = array_values(array_filter($this->app->make(BuildingRoster::class)->at(CarbonImmutable::now()->toDateTimeImmutable()), static fn (RosterEntry $entry): bool => $entry->person->id === $person->id));
        $this->assertSame([$top], array_map(static fn (RosterEntry $entry): string => $entry->area->public_id, $roster), 'On the roster once, under the area at the top (HW-10).');
    }

    public function test_listing_an_events_record_asks_its_permission_a_recent_reauthentication_and_refuses_a_field_it_does_not_declare(): void
    {
        $admin = $this->admin(self::everyPermissionOf([Area::Access]));
        $start = CarbonImmutable::now()->utc()->addHours(3);
        [$event] = $this->classWithPass(new EventAccess([], [], 900, 900, true), $start);

        $this->eventRecords($event, '', $admin['headers'])->assertStatus(403)->assertJsonPath('error.permission', 'events.eventRegistration.view');
        $viewer = $this->admin(self::everyPermissionOf([Area::Events]));
        $this->eventRecords($event, '', $viewer['headers'])->assertStatus(200);
        $this->eventRecords($event, 'allowed=perhaps', $viewer['headers'])->assertStatus(400);
        $this->eventRecords($event, 'reason=suspended', $viewer['headers'])->assertStatus(400);
        $this->callOperation('GET', '/api/v1/events/'.$this->ids->next()->value.'/accessRecords', headers: $viewer['headers'])->assertStatus(404);
        $this->reauthentications->given = false;
        $this->eventRecords($event, '', $viewer['headers'])->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
    }

    public function test_the_events_record_shows_no_more_than_its_registrations(): void
    {
        $admin = $this->admin(self::everyPermissionOf([Area::Access]));
        $door = $this->area($admin['headers']);
        $reader = $this->readerAt($admin['headers'], 'area', $door);
        $start = CarbonImmutable::now()->utc()->addHours(3);
        [$event, $registration, $text] = $this->classWithPass(new EventAccess([$this->areaKey($door)], [], 900, 900, false), $start);
        $person = $this->personOf($registration);
        $this->travelTo($start);
        $this->scan($text, $reader['key']);
        $this->scan($text, $reader['key']);
        $this->travelBack();
        $eventsAlone = $this->admin(self::everyPermissionOf([Area::Events]));
        $withNames = $this->admin([...self::everyPermissionOf([Area::Events]), Permission::MembersPersonView]);
        $accessAlone = $this->admin([...self::everyPermissionOf([Area::Access]), Permission::MembersPersonView]);

        $this->assertSame([$registration->public_id], array_column((array) $this->callOperation('GET', '/api/v1/events/'.$event->public_id.'/registrations', headers: $eventsAlone['headers'])->assertStatus(200)->json('items'), 'id'), 'The registrations list gives the registration by its own permission.');
        $this->assertCount(2, (array) $this->eventRecords($event, '', $eventsAlone['headers'])->assertStatus(200)->json('items'), 'So does the access record of the class.');
        $items = $this->eventRecords($event, '', $withNames['headers'])->assertStatus(200)->json('items');
        $this->assertIsArray($items);
        $this->assertCount(2, $items);
        $this->assertSame([$registration->public_id, $person->public_id], [$items[0]['eventRegistrationId'], $items[0]['person']['id']]);
        $whole = $this->callOperation('GET', '/api/v1/accessRecords?personId='.$person->public_id, headers: $accessAlone['headers'])->assertStatus(200);
        $this->assertSame([$person->public_id, null], [$whole->json('items.0.person.id'), $whole->json('items.0.eventRegistrationId')], 'A caller who may not see registrations is not given one.');
    }

    public function test_the_events_record_gives_every_check_and_the_doors_unlock_to_every_reader_of_it(): void
    {
        $admin = $this->admin(self::everyPermissionOf([Area::Access]));
        $doorId = $this->area($admin['headers']);
        $door = $this->areaKey($doorId);
        $reader = $this->readerAt($admin['headers'], 'area', $doorId);
        $start = CarbonImmutable::now()->utc()->addHours(3)->startOfMinute();
        [$event, , $text] = $this->classWithPass(new EventAccess([$door], [], 900, 900, false, [$door => 3600]), $start);
        $this->travelTo($start->subMinutes(10));
        $this->current($reader['key'])->assertStatus(200);
        $unlock = $this->stored(AccessRecord::class)->where('event_id', $event->id)->where('action', AccessAction::Unlock->value)->sole();
        $this->travel(1)->minutes();
        $this->scan($text, $reader['key']);
        $this->travel(1)->minutes();
        $this->scan($text, $reader['key']);
        $this->travelBack();
        $eventsAlone = $this->admin(self::everyPermissionOf([Area::Events]));
        $withNames = $this->admin([...self::everyPermissionOf([Area::Events]), Permission::MembersPersonView]);

        $named = $this->walkedEventRecords($event, '', $withNames['headers']);
        $this->assertCount(3, $named, 'A caller who may name the registrant is given both checks and the unlock.');
        $this->assertSame($unlock->public_id, $named[2]);
        $this->assertSame($named, $this->walkedEventRecords($event, '', $eventsAlone['headers']), 'A caller who may not see people is given the same entries: each is read by the record\'s own permission.');
        $this->assertSame($named, $this->walkedEventRecords($event, 'allowed=true', $withNames['headers']), 'The filter by result keeps the same entries.');
    }

    public function test_a_record_names_a_class_pass_exactly_when_a_class_pass_was_shown(): void
    {
        $start = CarbonImmutable::now()->utc()->addHours(3);
        [, $registration] = $this->classWithPass(new EventAccess([], [], 900, 900, true), $start);
        $pass = $this->stored(ClassPass::class)->where('event_registration_id', $registration->id)->firstOrFail();
        $person = $this->personOf($registration);
        $rows = [
            'a pass named on a badge' => ['person_id' => $person->id, 'credential_type' => 'badge', 'class_pass_id' => $pass->id],
            'a class pass naming none' => ['person_id' => $person->id, 'credential_type' => 'classPass', 'class_pass_id' => null],
            'a pass named on nobody\'s' => ['person_id' => null, 'credential_type' => null, 'class_pass_id' => $pass->id],
        ];

        foreach ($rows as $name => $row) {
            try {
                DB::transaction(static function () use ($row): void {
                    (new AccessRecord([...$row, 'action' => AccessAction::Start, 'allowed' => false, 'reason' => AccessReason::CredentialUnknown, 'checked_at' => CarbonImmutable::now()->utc(), 'agreements_not_asked' => false]))->save();
                });
                $this->fail("The database kept {$name}.");
            } catch (QueryException $refused) {
                $this->assertStringContainsString('access_records_class_pass_with_its_type', $refused->getMessage(), $name);
            }
        }
    }

    public function test_a_moved_class_moves_the_window_and_a_canceled_seat_or_class_stops_the_pass(): void
    {
        $admin = $this->admin(self::everyPermissionOf([Area::Access]));
        $door = $this->area($admin['headers'], $this->area($admin['headers']));
        $reader = $this->readerAt($admin['headers'], 'area', $door);
        $access = new EventAccess([$this->areaKey($door)], [], 900, 900, false);
        $start = CarbonImmutable::now()->utc()->addHours(3)->startOfMinute();
        [$event, $registration, $text] = $this->classWithPass($access, $start);
        [, $second, $secondText] = $this->classWithPass($access, $start);
        [$canceledEvent, , $canceledText] = $this->classWithPass($access, $start);

        $moved = $start->addDays(2);
        $meeting = $this->stored(EventMeeting::class)->where('event_id', $event->id)->firstOrFail();
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(EventRepository::class)->schedule($event, new EventSchedule([new MeetingInput($meeting->public_id, $moved->toDateTimeImmutable(), $moved->addHours(2)->toDateTimeImmutable())], new EventPlaceInput(EventPlaceType::Elsewhere, words: 'Sample bench'), 'Moved')));
        $this->app->make(RegistrationFixture::class)->canceled($second, $this->personOf($second));
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(EventRepository::class)->cancel($canceledEvent, 'Called off'));

        $this->travelTo($start);
        $this->assertSame('passNotValidNow', $this->scan($text, $reader['key'])->json('reason'), 'The old time no longer holds.');
        $this->assertSame(['Pass not valid', 'Seat was canceled'], [$this->scan($secondText, $reader['key'])->json('line1'), $this->scan($secondText, $reader['key'])->json('line2')]);
        $this->assertSame(['registrationCanceled', 'Class was canceled'], [$this->scan($canceledText, $reader['key'])->json('reason'), $this->scan($canceledText, $reader['key'])->json('line2')]);
        $this->travelTo($moved);
        $this->assertTrue($this->scan($text, $reader['key'])->json('allowed'), 'The same pass works at the new time.');
        $this->assertSame(1, $this->stored(ClassPass::class)->where('event_registration_id', $registration->id)->whereNull('replaced_at')->count(), 'Nothing was revoked or issued.');
    }

    public function test_a_class_in_two_areas_opens_each_and_a_tool_inside_one_for_its_part_alone(): void
    {
        $admin = $this->admin(self::everyPermissionOf([Area::Access]));
        $building = $this->area($admin['headers']);
        $classroom = $this->area($admin['headers'], $building);
        $shop = $this->area($admin['headers'], $building);
        $toolId = $this->tool($admin['headers'], $shop);
        $atClassroom = $this->readerAt($admin['headers'], 'area', $classroom);
        $atTool = $this->readerAt($admin['headers'], 'tool', $toolId);
        $start = CarbonImmutable::now()->utc()->addHours(3)->startOfMinute();
        [$event, , $text] = $this->classWithPass(new EventAccess([$this->areaKey($classroom), $this->areaKey($shop)], [$this->toolKey($toolId) => false], 900, 900, false), $start);
        $meeting = $this->stored(EventMeeting::class)->where('event_id', $event->id)->sole();
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(EventRepository::class)->schedule($event, new EventSchedule([new MeetingInput($meeting->public_id, $start->toDateTimeImmutable(), $start->addHours(2)->toDateTimeImmutable(), [
            new MeetingAreaInput($classroom, $start->toDateTimeImmutable(), $start->addHour()->toDateTimeImmutable()),
            new MeetingAreaInput($shop, $start->addHour()->toDateTimeImmutable(), $start->addHours(2)->toDateTimeImmutable()),
        ])], new EventPlaceInput(EventPlaceType::Area), 'Held in two areas.')));

        $this->travelTo($start);
        $this->assertTrue($this->scan($text, $atClassroom['key'])->json('allowed'), 'The classroom in its hour.');
        $this->assertSame('passNotValidNow', $this->scan($text, $atTool['key'])->json('reason'), 'The tool in the shop waits for the shop\'s part.');
        $this->travelTo($start->addMinutes(45));
        $this->assertTrue($this->scan($text, $atTool['key'])->json('allowed'), 'From a quarter of an hour before the shop\'s part.');
        $this->travelTo($start->addMinutes(80));
        $this->assertSame('passNotValidNow', $this->scan($text, $atClassroom['key'])->json('reason'), 'The classroom is shut after its hour, while the class goes on.');
        $this->assertTrue($this->scan($text, $atTool['key'])->json('allowed'));
    }

    public function test_an_outside_door_and_a_tool_wait_for_an_instructor_and_an_inner_door_does_not(): void
    {
        $admin = $this->admin(self::everyPermissionOf([Area::Access]));
        $outside = $this->area($admin['headers']);
        $inner = $this->area($admin['headers'], $outside);
        $toolId = $this->tool($admin['headers'], $inner);
        $atOutside = $this->readerAt($admin['headers'], 'area', $outside);
        $atInner = $this->readerAt($admin['headers'], 'area', $inner);
        $atTool = $this->readerAt($admin['headers'], 'tool', $toolId);
        $start = CarbonImmutable::now()->utc()->addHours(3);
        [, , $text] = $this->classWithPass(new EventAccess([$this->areaKey($outside), $this->areaKey($inner)], [$this->toolKey($toolId) => true], 900, 900, true), $start);
        [, , $alone] = $this->classWithPass(new EventAccess([$this->areaKey($outside)], [$this->toolKey($toolId) => false], 900, 900, false), $start);

        $this->travelTo($start);
        $this->assertSame(['Not open yet', 'Wait for instructor'], [$this->scan($text, $atTool['key'])->json('line1'), $this->scan($text, $atTool['key'])->json('line2')]);
        $this->assertSame('instructorNotPresent', $this->scan($text, $atOutside['key'])->json('reason'), 'The outermost area with a reader waits by the class\'s setting.');
        $this->assertTrue($this->scan($text, $atInner['key'])->json('allowed'), 'An area inside one with a reader is an inner door, and waits for nobody.');
        $this->assertSame([true, true], [$this->scan($alone, $atTool['key'])->json('allowed'), $this->scan($alone, $atOutside['key'])->json('allowed')], 'A class set to the pass alone opens both.');
    }

    public function test_a_building_inside_a_site_with_no_reader_has_the_outside_door_until_the_site_has_one(): void
    {
        $admin = $this->admin(self::everyPermissionOf([Area::Access]));
        $site = $this->area($admin['headers']);
        $building = $this->area($admin['headers'], $site);
        $atBuilding = $this->readerAt($admin['headers'], 'area', $building);
        $start = CarbonImmutable::now()->utc()->addHours(3);
        [, , $text] = $this->classWithPass(new EventAccess([$this->areaKey($building)], [], 900, 900, true), $start);

        $this->travelTo($start);
        $this->assertSame('instructorNotPresent', $this->scan($text, $atBuilding['key'])->json('reason'), 'The site has no reader, so the building\'s door is the way in.');
        $this->travelBack();
        $this->readerAt($admin['headers'], 'area', $site);
        $this->travelTo($start);
        $this->assertTrue($this->scan($text, $atBuilding['key'])->json('allowed'), 'Once the site has a reader, the building\'s door is an inner door.');
    }

    public function test_a_reader_above_counts_only_while_it_can_ask(): void
    {
        $admin = $this->admin(self::everyPermissionOf([Area::Access]));
        $buildings = [];
        foreach (['retired', 'never set up', 'revoked', 'at a tool above', 'two areas above', 'working'] as $case) {
            $top = $this->area($admin['headers']);
            $site = $case === 'two areas above' ? $this->area($admin['headers'], $top) : $top;
            $building = $this->area($admin['headers'], $site);
            $atBuilding = $this->readerAt($admin['headers'], 'area', $building);
            match ($case) {
                'retired' => $this->callOperationFromRead('DELETE', '/api/v1/hardware/'.$this->readerAt($admin['headers'], 'area', $site)['id'], null, $admin['headers'])->assertStatus(200),
                'never set up' => $this->locate($admin['headers'], $this->addReader($admin['headers'])['id'], 'area', $site)->assertStatus(200),
                'revoked' => $this->revokeKeyOf($this->readerAt($admin['headers'], 'area', $site)['id']),
                'at a tool above' => $this->readerAt($admin['headers'], 'tool', $this->tool($admin['headers'], $site)),
                'two areas above' => $this->readerAt($admin['headers'], 'area', $top),
                'working' => $this->readerAt($admin['headers'], 'area', $site),
            };
            $buildings[$case] = [$building, $atBuilding['key']];
            // A reader's set-up is counted by the address it comes from, so each case waits out the last one's count.
            $this->travel(2)->minutes();
        }
        $start = CarbonImmutable::now()->utc()->addHours(3);
        $doors = [];
        foreach ($buildings as $case => [$building, $key]) {
            [, , $text] = $this->classWithPass(new EventAccess([$this->areaKey($building)], [], 900, 900, true), $start);
            $doors[$case] = [$text, $key];
        }

        $this->travelTo($start);
        $responses = array_map(function (array $door): mixed {
            $answer = $this->scan($door[0], $door[1]);

            return $answer->json('allowed') === true ? 'allowed' : $answer->json('reason');
        }, $doors);
        $this->assertSame([
            'retired' => 'instructorNotPresent',
            'never set up' => 'instructorNotPresent',
            'revoked' => 'instructorNotPresent',
            'at a tool above' => 'instructorNotPresent',
            'two areas above' => 'allowed',
            'working' => 'allowed',
        ], ApiTestCase::withoutTags($responses), 'A reader above that cannot ask leaves the door an outside door; one that can makes it an inner door, however far above.');
    }

    public function test_every_door_waits_where_no_area_above_has_a_reader(): void
    {
        $admin = $this->admin(self::everyPermissionOf([Area::Access]));
        $building = $this->area($admin['headers'], $this->area($admin['headers']));
        $firstRoom = $this->area($admin['headers'], $building);
        $secondRoom = $this->area($admin['headers'], $building);
        $atFirstRoom = $this->readerAt($admin['headers'], 'area', $firstRoom);
        $atSecondRoom = $this->readerAt($admin['headers'], 'area', $secondRoom);
        $start = CarbonImmutable::now()->utc()->addHours(3);
        [, , $text] = $this->classWithPass(new EventAccess([$this->areaKey($firstRoom), $this->areaKey($secondRoom)], [], 900, 900, true), $start);

        $this->travelTo($start);
        $this->assertSame(['instructorNotPresent', 'instructorNotPresent'], [$this->scan($text, $atFirstRoom['key'])->json('reason'), $this->scan($text, $atSecondRoom['key'])->json('reason')], 'Neither the site nor the building has a reader, so each room\'s door is a way in from outside, and each waits.');
    }

    public function test_a_registration_an_admin_made_opens_no_door_until_its_address_is_proven(): void
    {
        $admin = $this->admin(self::everyPermissionOf([Area::Access]));
        $door = $this->area($admin['headers']);
        $toolId = $this->tool($admin['headers'], $door);
        $atDoor = $this->readerAt($admin['headers'], 'area', $door);
        $atTool = $this->readerAt($admin['headers'], 'tool', $toolId);
        $start = CarbonImmutable::now()->utc()->addHours(3);
        [, $registration, $text] = $this->classWithPass(new EventAccess([$this->areaKey($door)], [$this->toolKey($toolId) => false], 900, 900, false), $start, proven: false);

        $this->travelTo($start);
        $this->assertSame(['Email not confirmed', 'Use button in email'], [$this->scan($text, $atDoor['key'])->json('line1'), $this->scan($text, $atDoor['key'])->json('line2')], 'An admin\'s act proves nobody\'s address.');
        $this->assertTrue($this->scan($text, $atTool['key'])->json('allowed'), 'A tool asks nothing of the address.');
        $this->app->make(RegistrationAddressConfirmations::class)->press($registration);
        $this->assertTrue($this->scan($text, $atDoor['key'])->json('allowed'), 'The press proves it.');
    }

    public function test_a_pass_asks_the_agreements_and_the_age_after_its_own_steps_as_a_member_and_a_registration_are_asked(): void
    {
        $admin = $this->admin([...self::everyPermissionOf([Area::Access, Area::Events]), Permission::MembersPersonView]);
        $door = $this->area($admin['headers']);
        $atDoor = $this->readerAt($admin['headers'], 'area', $door);
        $start = CarbonImmutable::now()->utc()->addHours(3)->startOfMinute();
        $access = new EventAccess([$this->areaKey($door)], [], 900, 900, false);
        [, $registration, $text] = $this->classWithPass($access, $start);
        $checks = $this->app->make(AccessCheckFixture::class);
        $member = $checks->inGoodStanding();
        $registered = $checks->lapsed();
        $this->classWithPass($access, $start, $registered);
        $badges = [];
        foreach ([$member, $registered] as $person) {
            $phone = PhoneKey::make();
            $enrollment = $this->app->make(BadgeEnrollments::class)->enroll($person, $phone->publicKey(), 'Sample phone');
            $this->assertInstanceOf(BadgeEnrollment::class, $enrollment);
            $badges[] = fn (): string => $this->badge($phone, $person, $enrollment);
        }
        $this->callOperation('PUT', '/api/v1/areas/'.$door.'/ageLines', ['ageLines' => [['fromAge' => 18, 'line' => 'notAtAll']]], $this->withTagOf('/api/v1/areas/'.$door, $admin['headers']))->assertStatus(200);
        $signedAgreements = $this->app->make(SignedAgreementFixture::class);
        $unsigned = $signedAgreements->agreement();
        $signedAgreements->requireOn($this->stored(Place::class)->where('public_id', $door)->firstOrFail(), $unsigned);

        $this->travelTo($start->subMinutes(20));
        $this->assertSame('passNotValidNow', $this->scan($text, $atDoor['key'])->json('reason'), 'The pass\'s own reason comes first.');
        $this->travelTo($start->subMinutes(10));
        $missing = $this->scan($text, $atDoor['key']);
        $this->assertSame(['agreementMissing', 'Not signed yet', 'Sign on your phone', [$unsigned->public_id]], [$missing->json('reason'), $missing->json('line1'), $missing->json('line2'), array_column((array) $missing->json('missingAgreements'), 'id')], 'In its window, the agreement the door\'s area lists.');
        foreach ($badges as $index => $badge) {
            $asked = $this->scan($badge(), $atDoor['key']);
            $this->assertSame(['agreementMissing', [$unsigned->public_id]], [$asked->json('reason'), array_column((array) $asked->json('missingAgreements'), 'id')], $index === 0 ? 'A member at the same reader is asked the same.' : 'A member let in by their registration is asked the same.');
        }
        foreach ([$this->personOf($registration), $member, $registered] as $person) {
            $signedAgreements->sign($unsigned, $person);
        }
        $age = $this->scan($text, $atDoor['key']);
        $this->assertSame(['ageLimit', 'Not old enough', 'Ask an admin'], [$age->json('reason'), $age->json('line1'), $age->json('line2')], 'Then the age.');
        // A badge's code is used once, so the next codes are of a later second.
        $this->travel(2)->seconds();
        foreach ($badges as $badge) {
            $this->assertSame('ageLimit', $this->scan($badge(), $atDoor['key'])->json('reason'), 'Signed: the same step after it.');
        }
    }

    public function test_a_visitor_on_a_pass_and_a_lapsed_member_on_a_registration_pass_a_members_only_agreement_a_member_is_asked(): void
    {
        $admin = $this->admin([...self::everyPermissionOf([Area::Access, Area::Events]), Permission::MembersPersonView]);
        $door = $this->area($admin['headers']);
        $atDoor = $this->readerAt($admin['headers'], 'area', $door);
        $start = CarbonImmutable::now()->utc()->addHours(3)->startOfMinute();
        $access = new EventAccess([$this->areaKey($door)], [], 900, 900, false);
        [, , $text] = $this->classWithPass($access, $start);
        $checks = $this->app->make(AccessCheckFixture::class);
        $member = $checks->inGoodStanding();
        $registered = $checks->lapsed();
        $this->classWithPass($access, $start, $registered);
        $badges = [];
        foreach ([$member, $registered] as $person) {
            $phone = PhoneKey::make();
            $enrollment = $this->app->make(BadgeEnrollments::class)->enroll($person, $phone->publicKey(), 'Sample phone');
            $this->assertInstanceOf(BadgeEnrollment::class, $enrollment);
            $badges[] = fn (): string => $this->badge($phone, $person, $enrollment);
        }
        $signedAgreements = $this->app->make(SignedAgreementFixture::class);
        $membersOnly = $signedAgreements->agreement();
        $this->assertInstanceOf(Document::class, $this->app->make(DocumentRepository::class)->change($membersOnly, new DocumentChange(true, new PeopleSetChoice(PeopleSetKey::GoodStanding)), null));
        $signedAgreements->requireOn($this->stored(Place::class)->where('public_id', $door)->firstOrFail(), $membersOnly);

        $this->travelTo($start->subMinutes(10));
        $this->assertTrue($this->scan($text, $atDoor['key'])->json('allowed'), 'A visitor on a pass is not asked a members\' agreement.');
        $asked = $this->scan($badges[0](), $atDoor['key']);
        $this->assertSame(['agreementMissing', [$membersOnly->public_id]], [$asked->json('reason'), array_column((array) $asked->json('missingAgreements'), 'id')], 'A member is.');
        $this->travel(2)->seconds();
        $this->assertTrue($this->scan($badges[1](), $atDoor['key'])->json('allowed'), 'A lapsed member let in by their registration is not.');
        // Made for everyone again, so no later test at these areas meets an agreement for a set.
        $this->app->make(DocumentRepository::class)->change($membersOnly, new DocumentChange(true, null), null);
    }

    public function test_a_pass_of_an_imported_member_in_good_standing_is_not_asked_for_the_agreements_before_the_day(): void
    {
        $admin = $this->admin([...self::everyPermissionOf([Area::Access, Area::Events]), Permission::MembersPersonView]);
        $door = $this->area($admin['headers']);
        $atDoor = $this->readerAt($admin['headers'], 'area', $door);
        $signedAgreements = $this->app->make(SignedAgreementFixture::class);
        $signedAgreements->requireOn($this->stored(Place::class)->where('public_id', $door)->firstOrFail(), $signedAgreements->agreement());
        $person = $this->app->make(PersonFixture::class)->person();
        $start = CarbonImmutable::now()->utc()->addHours(3)->startOfMinute();
        [, , $text] = $this->classWithPass(new EventAccess([$this->areaKey($door)], [], 900, 900, false), $start, $person, signs: false);
        $this->assertNotSame('', $text, 'Registered as a nonmember, so given a pass.');
        $this->app->make(MembershipFixture::class)->inGoodStanding(holder: $person);
        DB::transaction(static function () use ($person): void {
            $source = new PluginRecord(['name' => 'Source'.bin2hex(random_bytes(4)), 'state' => PluginState::InUse, 'manifest_version' => '1.0.0', 'manifest_hash' => str_repeat('a', 64)]);
            $source->save();
            (new ImportLink(['plugin_id' => $source->id, 'type' => ImportLinkType::Person, 'source_reference' => 'p-'.bin2hex(random_bytes(5)), 'person_id' => $person->id]))->save();
        });
        $this->travelTo($start->subMinutes(10));

        $this->assertSame('agreementMissing', $this->scan($text, $atDoor['key'])->json('reason'), 'With no day set, the pass is asked.');
        $this->app->make(SettingFixture::class)->set(AccessSettings::IMPORTED_MEMBERS_AGREEMENTS_ASKED_FROM, $this->app->make(MembershipDays::class)->dayOf($start->addDays(7)));
        $this->app->make(StoredSettings::class)->refresh();
        $this->assertTrue($this->scan($text, $atDoor['key'])->json('allowed'), 'Before the day, the grace is the member\'s, whatever the credential.');
        $this->assertTrue($this->stored(AccessRecord::class)->where('person_id', $person->id)->orderByDesc('id')->firstOrFail()->agreements_not_asked);
        // The stored settings outlive a test, so the day is emptied again.
        $this->app->make(SettingFixture::class)->set(AccessSettings::IMPORTED_MEMBERS_AGREEMENTS_ASKED_FROM, '');
    }

    public function test_a_registration_refunded_whole_stops_its_pass_and_its_members_badge_and_a_part_refund_stops_neither(): void
    {
        $admin = $this->admin(self::everyPermissionOf([Area::Access]));
        $door = $this->area($admin['headers'], $this->area($admin['headers']));
        $toolId = $this->tool($admin['headers'], $door);
        $atDoor = $this->readerAt($admin['headers'], 'area', $door);
        $atTool = $this->readerAt($admin['headers'], 'tool', $toolId);
        $access = new EventAccess([$this->areaKey($door)], [$this->toolKey($toolId) => false], 900, 900, false);
        $start = CarbonImmutable::now()->utc()->addHours(3)->startOfMinute();
        [$event, $registration, $text] = $this->classWithPass($access, $start, price: 4000);
        [, $twoPaid, $twoPaidText] = $this->classWithPass($access, $start, price: 4000, payments: 2);
        [, , $freeText] = $this->classWithPass($access, $start);
        $member = $this->app->make(AccessCheckFixture::class)->lapsed();
        [, $members] = $this->classWithPass($access, $start, $member, price: 4000);
        $phone = PhoneKey::make();
        $enrollment = $this->app->make(BadgeEnrollments::class)->enroll($member, $phone->publicKey(), 'Sample phone');
        $this->assertInstanceOf(BadgeEnrollment::class, $enrollment);
        $seats = $this->app->make(SeatsTaken::class)->of([$event->id]);

        $this->travelTo($start);
        $this->refund($this->paymentsOf($registration)[0], 1000);
        $this->assertSame([true, true], [$this->scan($text, $atDoor['key'])->json('allowed'), $this->scan($text, $atTool['key'])->json('allowed')], 'A part refund stops nothing.');
        $this->refund($this->paymentsOf($registration)[0], 3000);
        foreach ([$atDoor, $atTool] as $reader) {
            $refused = $this->scan($text, $reader['key']);
            $this->assertSame([false, 'registrationCanceled', 'Seat was refunded'], [$refused->json('allowed'), $refused->json('reason'), $refused->json('line2')], 'Everything paid went back.');
        }
        $this->refund($this->paymentsOf($twoPaid)[0], 2000);
        $this->assertSame([true, true], [$this->scan($twoPaidText, $atDoor['key'])->json('allowed'), $this->scan($twoPaidText, $atTool['key'])->json('allowed')], 'One of its two payments refunded is a part.');
        $this->assertSame([true, true], [$this->scan($freeText, $atDoor['key'])->json('allowed'), $this->scan($freeText, $atTool['key'])->json('allowed')], 'A free registration paid nothing to give back.');
        $this->assertTrue($this->scan($this->badge($phone, $member, $enrollment), $atDoor['key'])->json('allowed'), 'The member comes in by the registration.');
        $this->refund($this->paymentsOf($members)[0], 4000);
        $this->travelTo($start->addSeconds(5));
        $this->assertSame('membershipLapsed', $this->scan($this->badge($phone, $member, $enrollment), $atDoor['key'])->json('reason'), 'Refunded whole, the registration lets the badge in no more.');
        $this->travelTo($start->addSeconds(10));
        $this->assertSame('membershipLapsed', $this->scan($this->badge($phone, $member, $enrollment), $atTool['key'])->json('reason'));

        $kept = $this->stored(Registration::class)->whereKey($registration->id)->sole();
        $this->assertSame([true, null], [$kept->confirmed_at !== null, $kept->canceled_at], 'The registration stays confirmed until an admin cancels it.');
        $this->assertSame($seats, $this->app->make(SeatsTaken::class)->of([$event->id]), 'Its seat stays taken.');
        $this->assertSame(1, $this->stored(ClassPass::class)->where('event_registration_id', $registration->id)->whereNull('replaced_at')->count(), 'Nothing was revoked.');
    }

    public function test_a_member_registered_for_a_class_comes_in_by_their_own_badge_and_the_record_names_no_pass(): void
    {
        $admin = $this->admin(self::everyPermissionOf([Area::Access]));
        $door = $this->area($admin['headers'], $this->area($admin['headers']));
        $other = $this->area($admin['headers'], $this->area($admin['headers']));
        $atDoor = $this->readerAt($admin['headers'], 'area', $door);
        $atOther = $this->readerAt($admin['headers'], 'area', $other);
        $start = CarbonImmutable::now()->utc()->addHours(3);
        $member = $this->app->make(AccessCheckFixture::class)->lapsed();
        $this->classWithPass(new EventAccess([$this->areaKey($door)], [], 900, 900, false), $start, $member);
        $phone = PhoneKey::make();
        $enrollment = $this->app->make(BadgeEnrollments::class)->enroll($member, $phone->publicKey(), 'Sample phone');
        $this->assertInstanceOf(BadgeEnrollment::class, $enrollment);

        $this->travelTo($start->subHour());
        $this->assertSame('membershipLapsed', $this->scan($this->badge($phone, $member, $enrollment), $atDoor['key'])->json('reason'), 'Outside the window, the membership answers.');
        $this->travelTo($start);
        $allowed = $this->scan($this->badge($phone, $member, $enrollment), $atDoor['key']);
        $this->assertSame([true, 'Go ahead'], [$allowed->json('allowed'), $allowed->json('line2')]);
        $this->travelTo($start->addSeconds(5));
        $this->assertSame('membershipLapsed', $this->scan($this->badge($phone, $member, $enrollment), $atOther['key'])->json('reason'));
        $record = $this->stored(AccessRecord::class)->where('person_id', $member->id)->where('allowed', true)->firstOrFail();
        $this->assertSame([AccessCredentialType::Badge, null], [$record->credential_type, $record->class_pass_id]);
    }

    public function test_any_text_costs_the_same_work_and_a_replaced_pass_is_nobodys(): void
    {
        $admin = $this->admin(self::everyPermissionOf([Area::Access]));
        $door = $this->area($admin['headers'], $this->area($admin['headers']));
        $reader = $this->readerAt($admin['headers'], 'area', $door);
        $signedAgreements = $this->app->make(SignedAgreementFixture::class);
        $signedAgreements->requireOn($this->stored(Place::class)->where('public_id', $door)->firstOrFail(), $signedAgreements->agreement());
        $start = CarbonImmutable::now()->utc()->addHours(3);
        [, $registration, $replaced] = $this->classWithPass(new EventAccess([$this->areaKey($door)], [], 900, 900, true), $start);
        $passes = $this->app->make(ClassPasses::class);
        $upTo = $passes->lastWorking($registration);
        $this->assertNotNull($upTo);
        $passes->reissue($registration, $upTo);
        $this->travelTo($start);
        $this->scan($this->newText(), $reader['key']);

        $responses = [];
        $counts = [];
        $records = [];
        foreach (['not a pass at all', $this->newText(), $replaced] as $text) {
            $before = (int) $this->stored(AccessRecord::class)->max('id');
            $this->statements = [];
            $responses[] = $this->scan($text, $reader['key'])->getContent();
            $counts[] = count($this->statements);
            $written = $this->stored(AccessRecord::class)->where('id', '>', $before)->get()->all();
            $this->assertCount(1, $written);
            $records[] = array_diff_key($written[0]->getAttributes(), array_flip(['id', 'public_id', 'checked_at', 'created_at', 'updated_at']));
        }

        $this->assertSame('{"allowed":false,"reason":"credentialUnknown","line1":"Code not known","line2":"Ask for a new one","sessionId":"","seconds":0,"missingAgreements":[]}', $responses[0]);
        $this->assertSame([$responses[0], $responses[0]], [$responses[1], $responses[2]]);
        $this->assertSame([$counts[0], $counts[0]], [$counts[1], $counts[2]], 'The same statements for every text.');
        $this->assertSame([$records[0], $records[0]], [$records[1], $records[2]]);
        $this->assertNull($records[0]['class_pass_id']);
    }

    /**
     * Call an operation, as the base class does, forgetting the access record's form requests after it.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        $this->app->forgetInstance(ListAccessRecordsRequest::class);
        $this->app->forgetInstance(ListEventAccessRecordsRequest::class);

        return $response;
    }

    /**
     * A class made through the events part, named "Sample class", held elsewhere, free, with one meeting of
     * two hours, given its access, and a person registered for it by an admin; a nonmember is given a pass
     * of a text of this test's own. The person registered is current in the agreement unless told otherwise.
     * A class with a price is the same price for everyone, and its invoice is paid in full before the pass.
     *
     * @param  EventAccess  $access  What its registrations open.
     * @param  CarbonImmutable  $start  Its meeting's start.
     * @param  ?Person  $person  Who is registered; a new nonmember where none is given.
     * @param  bool  $proven  Whether the registration's address is then proven, as the press of its button proves it.
     * @param  bool  $signs  Whether the person registered is made current in the agreement and every agreement the areas at the top list.
     * @param  int  $price  Its price, in minor units; free at nothing.
     * @param  int  $payments  How many payments of equal parts pay its invoice.
     * @return array{0: Event, 1: Registration, 2: string} The class, the registration, and the pass's text, empty for a member's.
     */
    private function classWithPass(EventAccess $access, CarbonImmutable $start, ?Person $person = null, bool $proven = true, bool $signs = true, int $price = 0, int $payments = 1): array
    {
        $course = $this->app->make(CourseFixture::class)->withTwoPrices($price, $price, 0, 8);
        $courseId = ($this->app->make(Courses::class)->find($course->public_id) ?? throw new \LogicException('The course is on record.'))->id;
        $event = $this->app->make(EventFixture::class)->event('Sample class', [$this->app->make(EventCategoryFixture::class)->category()], new EventPlaceInput(EventPlaceType::Elsewhere, words: 'Sample bench'), $start->toDateTimeImmutable(), ['courseId' => $courseId, 'agreementsAsked' => false]);
        $set = $this->app->make(EventRepository::class)->setAccess($event, $access);
        $this->assertInstanceOf(Event::class, $set);
        $people = $this->app->make(PersonFixture::class);
        $registrant = $person ?? $people->person();
        if ($signs) {
            $this->app->make(SignedAgreementFixture::class)->current($registrant);
        }
        $registration = $this->app->make(RegistrationFixture::class)->byAdmin($event, $registrant, $people->person(), withoutCharge: $price === 0);
        if ($price > 0) {
            $invoice = $this->stored(Invoice::class)->whereKey($registration->invoice_id)->firstOrFail();
            for ($paid = 0; $paid < $payments; $paid++) {
                DB::transaction(fn (): Payment => $this->app->make(LedgerFixture::class)->pay($invoice, intdiv($price, $payments)));
            }
            $registration = $this->stored(Registration::class)->whereKey($registration->id)->firstOrFail();
            $this->assertNotNull($registration->confirmed_at, 'Paid in full, it is confirmed.');
        }
        if ($proven) {
            $this->app->make(RegistrationAddressConfirmations::class)->press($registration);
        }
        if (! ClassPasses::isFor($registration)) {
            return [$event, $registration, ''];
        }
        $text = ClassPassText::parse($this->newText()) ?? throw new \LogicException('The text has the shape of a pass.');
        $this->app->make(ClassPasses::class)->issueKnown($registration, $text);

        return [$event, $registration, $text->text()];
    }

    /**
     * The payments of a registration's invoice, the first first.
     *
     * @param  Registration  $registration  The registration, paid.
     * @return list<Payment>
     */
    private function paymentsOf(Registration $registration): array
    {
        return array_values($this->stored(Payment::class)->whereIn('id', DB::table('payment_allocations')->select('payment_id')
            ->whereIn('invoice_line_id', DB::table('invoice_lines')->select('id')->where('invoice_id', $registration->invoice_id)))->orderBy('id')->get()->all());
    }

    /**
     * Record money of a payment given back, as an admin records a refund on the ledger.
     *
     * @param  Payment  $payment  The payment.
     * @param  int  $amount  How much, in minor units.
     */
    private function refund(Payment $payment, int $amount): void
    {
        $ledger = $this->app->make(LedgerFixture::class);
        $refund = DB::transaction(fn (): Refund|Refusal => $this->app->make(Ledger::class)->recordExternalRefund($payment, new Money($amount, $payment->currency), $ledger->day(0), 'Given back.', null, ActedBy::person($this->app->make(PersonFixture::class)->person())));
        $this->assertNotInstanceOf(Refusal::class, $refund);
    }

    /**
     * A pass's text of the production shape that no pass has.
     */
    private function newText(): string
    {
        return 'mhp_'.substr($this->ids->next()->value.$this->ids->next()->value, 0, 43);
    }

    /**
     * The person a registration is for.
     *
     * @param  Registration  $registration  The registration.
     */
    private function personOf(Registration $registration): Person
    {
        return $this->stored(Person::class)->whereKey($registration->person_id)->firstOrFail();
    }

    /**
     * Every page of an event's access record, one entry a page, each page but the last full.
     *
     * @param  Event  $event  The event.
     * @param  string  $query  The filters, without the page's.
     * @param  array<string, string>  $as  The caller's headers.
     * @return list<string> The entries' ids, in the list's order.
     */
    private function walkedEventRecords(Event $event, string $query, array $as): array
    {
        $walked = [];
        $cursor = null;
        do {
            $response = $this->eventRecords($event, ltrim($query.'&limit=1'.($cursor === null ? '' : '&cursor='.urlencode($cursor)), '&'), $as)->assertStatus(200);
            $items = (array) $response->json('items');
            $cursor = $response->json('nextCursor');
            $this->assertCount(is_string($cursor) ? 1 : count($items), $items);
            $this->assertNotSame([], $items, 'No page is empty.');
            foreach ($items as $item) {
                $this->assertIsArray($item);
                $walked[] = (string) $item['id'];
            }
        } while (is_string($cursor));

        return $walked;
    }

    /**
     * Revoke the key a piece of hardware holds now, through the integration keys' service.
     *
     * @param  string  $hardwareId  The piece's id.
     */
    private function revokeKeyOf(string $hardwareId): void
    {
        $piece = (new Hardware)->newQuery()->where('public_id', $hardwareId)->sole();
        $this->app->make(IntegrationKeyService::class)->revoke((new IntegrationKey)->newQuery()->where('hardware_id', $piece->id)->whereNull('revoked_at')->sole());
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
     * A fresh code of an enrolled phone.
     *
     * @param  PhoneKey  $phone  The phone's key.
     * @param  Person  $person  Whose it is.
     * @param  BadgeEnrollment  $enrollment  The phone's enrollment.
     */
    private function badge(PhoneKey $phone, Person $person, BadgeEnrollment $enrollment): string
    {
        return $phone->code($person->public_id, $enrollment->public_id, CarbonImmutable::now()->getTimestamp() - 1);
    }

    /**
     * Check a text with start, as a reader does.
     *
     * @param  string  $text  What was scanned.
     * @param  string  $key  The reader's key.
     * @return TestResponse<Response>
     */
    private function scan(string $text, string $key): TestResponse
    {
        $answer = $this->callOperation('POST', '/api/v1/access/check', ['credential' => $text, 'action' => 'start'], $this->withKey($key))->assertStatus(200);
        // A check allowed at a tool opens a session, which its reader ends at once, so each scan here is decided afresh.
        if ($answer->json('sessionId') !== '') {
            $this->callOperationFromRead('POST', '/api/v1/toolSessions/'.$answer->json('sessionId').'/end', [], $this->withKey($key))->assertStatus(204);
        }

        return $answer;
    }

    /**
     * A page of an event's access record.
     *
     * @param  Event  $event  The event.
     * @param  string  $query  The query, without its question mark.
     * @param  array<string, string>  $as  The caller's headers.
     * @return TestResponse<Response>
     */
    private function eventRecords(Event $event, string $query, array $as): TestResponse
    {
        return $this->callOperation('GET', '/api/v1/events/'.$event->public_id.'/accessRecords'.($query === '' ? '' : '?'.$query), headers: $as);
    }
}
