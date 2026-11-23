<?php

declare(strict_types=1);

namespace Tests\Feature\Access;

use App\Contracts\Access\AccessPresence;
use App\Contracts\People\PersonRecords;
use App\Enums\Access\AccessAction;
use App\Enums\Access\AccessCredentialType;
use App\Enums\Access\AccessReason;
use App\Models\Access\AccessRecord;
use App\Models\Areas\Area;
use App\Models\People\Person;
use App\Models\Tools\Tool;
use App\Services\Access\BuildingRoster;
use App\Services\Areas\Areas;
use App\Services\Settings\SettingsStore;
use App\Services\Settings\StoredSettings;
use App\Support\Access\AccessSettings;
use App\Support\Access\Presence;
use App\Support\Access\RosterEntry;
use App\Support\People\NewPerson;
use App\Support\Refusal;
use App\Support\Settings\SettingView;
use Carbon\CarbonImmutable;
use Database\Fixtures\MembershipFixture;
use Database\Fixtures\SettingFixture;
use Database\Fixtures\SignedAgreementFixture;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\Certifications\CertificationsTestCase;
use Tests\Support\Badges\BadgeCodes;

/**
 * Who is in the building (docs/design.md HW-10, R592, ACC-29, P6), the clock stopped: an allowed scan at an
 * outside door, at an inner door and at a tool each put the person on the roster under the area at the
 * top; a refused scan does not; a scan older than the setting does not, and one at its edge does; a later
 * scan renews; a person in two areas at the top is listed once, under the later; a person under 18 and a
 * nonmember are rows like any other (a class pass's person is {@see ClassPassCheckTest}); a retired area
 * at the top lists nobody; and the roster's statements do not grow with the people on it. It is the one
 * function of presence, read one way: nothing is stored. Its setting runs from a quarter of an hour to a
 * day, and starts at four hours.
 */
final class BuildingRosterTest extends CertificationsTestCase
{
    /** How long a person stays on the roster in these tests: an hour. */
    private const int SECONDS = 3600;

    /** @var array{person: Person, headers: array<string, string>} */
    private array $keeper;

    /** How many statements the test has seen. */
    private int $statements = 0;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
        $this->app->make(SettingFixture::class)->set(AccessSettings::BUILDING_PRESENCE_SECONDS, self::SECONDS);
        $this->app->make(StoredSettings::class)->refresh();
        $this->keeper = $this->keeper();
        DB::listen(function (QueryExecuted $query): void {
            $this->statements++;
        });
    }

    public function test_an_allowed_scan_at_an_outside_door_an_inner_door_or_a_tool_puts_a_person_under_the_area_at_the_top_and_a_refused_one_does_not(): void
    {
        $building = $this->area($this->keeper['headers']);
        $room = $this->area($this->keeper['headers'], $building);
        $saw = $this->tool($this->keeper['headers'], $room);
        [$atDoor, $atRoom, $atSaw] = [$this->readerAt('area', $building), $this->readerAt('area', $room), $this->readerAt('tool', $saw)];
        // The building lists an agreement of its own, which each person made below signs unless told not to.
        $signedAgreements = $this->app->make(SignedAgreementFixture::class);
        $signedAgreements->requireOn((new Area)->newQuery()->where('public_id', $building)->firstOrFail(), $signedAgreements->agreement());
        [$door, $doorCode] = $this->member();
        [$inner, $innerCode] = $this->member();
        [$tool, $toolCode] = $this->member();
        [$refused, $refusedCode] = $this->member(signs: false);

        $this->scan($doorCode, $atDoor)->assertJsonPath('allowed', true);
        $this->scan($innerCode, $atRoom)->assertJsonPath('allowed', true);
        $this->scan($toolCode, $atSaw)->assertJsonPath('allowed', true);
        $this->scan($refusedCode, $atDoor)->assertJsonPath('allowed', false);

        $roster = $this->byPerson($this->mine($this->roster(), [$door, $inner, $tool, $refused]));
        $this->assertSame([$door->id, $inner->id, $tool->id], array_keys($roster), 'A refused scan puts nobody on it.');
        foreach ($roster as $entry) {
            $this->assertSame($building, $entry->area->public_id, 'Each is under the area at the top.');
            $this->assertEquals(CarbonImmutable::now(), CarbonImmutable::instance($entry->lastCheckAt));
        }
    }

    public function test_a_scan_older_than_the_setting_is_off_it_one_at_the_edge_is_on_it_and_a_later_scan_renews(): void
    {
        $building = $this->areaOf($this->area($this->keeper['headers']));
        $now = CarbonImmutable::now();
        [$old] = $this->member();
        [$edge] = $this->member();
        [$renewed] = $this->member();
        $this->record($old, $building, $now->subSeconds(self::SECONDS + 1));
        $this->record($edge, $building, $now->subSeconds(self::SECONDS));
        $this->record($renewed, $building, $now->subSeconds(self::SECONDS + 600));
        $this->record($renewed, $building, $now->subSeconds(60));

        $roster = $this->byPerson($this->mine($this->roster(), [$old, $edge, $renewed]));

        $this->assertSame([$edge->id, $renewed->id], array_keys($roster));
        $this->assertEquals($now->subSeconds(60), CarbonImmutable::instance($roster[$renewed->id]->lastCheckAt), 'The later scan renews.');
        $this->travel(1)->seconds();
        $this->assertSame([$renewed->id], array_keys($this->byPerson($this->mine($this->roster(), [$old, $edge, $renewed]))), 'Past the edge, it is off.');
    }

    public function test_a_person_in_two_areas_at_the_top_is_listed_once_under_the_later(): void
    {
        $first = $this->areaOf($this->area($this->keeper['headers']));
        $second = $this->areaOf($this->area($this->keeper['headers']));
        $now = CarbonImmutable::now();
        [$both] = $this->member();
        [$back] = $this->member();
        $this->record($both, $first, $now->subMinutes(30));
        $this->record($both, $second, $now->subMinutes(10));
        $this->record($back, $second, $now->subMinutes(30));
        $this->record($back, $first, $now->subMinutes(10));

        $roster = $this->byPerson($this->mine($this->roster(), [$both, $back]));

        $this->assertSame([$both->id => $second->id, $back->id => $first->id], array_map(static fn (RosterEntry $entry): int => $entry->area->id, $roster));
    }

    public function test_a_person_under_18_and_a_nonmember_are_rows_like_any_other(): void
    {
        $building = $this->areaOf($this->area($this->keeper['headers']));
        $saw = $this->toolOf($this->tool($this->keeper['headers'], $building->public_id));
        [$child] = $this->member(CarbonImmutable::now()->subYears(12)->toDateTimeImmutable());
        [$visitor] = $this->member(member: false);
        $this->record($child, $saw, CarbonImmutable::now()->subMinutes(5));
        $this->record($visitor, $building, CarbonImmutable::now()->subMinutes(5));

        $roster = $this->byPerson($this->mine($this->roster(), [$child, $visitor]));

        $this->assertSame([$child->id => $building->id, $visitor->id => $building->id], array_map(static fn (RosterEntry $entry): int => $entry->area->id, $roster));
    }

    public function test_a_retired_area_at_the_top_lists_nobody(): void
    {
        $building = $this->areaOf($this->area($this->keeper['headers']));
        [$person] = $this->member();
        $this->record($person, $building, CarbonImmutable::now()->subMinutes(5));
        $this->assertCount(1, $this->mine($this->roster(), [$person]));

        DB::transaction(fn (): mixed => $this->app->make(Areas::class)->retire($building));

        $this->assertSame([], $this->mine($this->roster(), [$person]));
    }

    public function test_the_roster_is_by_name_and_its_statements_do_not_grow_with_the_people_on_it(): void
    {
        $building = $this->areaOf($this->area($this->keeper['headers']));
        $tag = bin2hex(random_bytes(3));
        $people = [];
        foreach (['Cara', 'abel', 'Bram'] as $name) {
            $people[] = $person = $this->person($name.' '.$tag);
            $this->record($person, $building, CarbonImmutable::now()->subMinutes(5));
        }
        $few = $this->statementsOf(fn (): array => $this->roster());
        for ($more = 0; $more < 5; $more++) {
            $this->record($this->person('Dana '.$tag.' '.$more), $building, CarbonImmutable::now()->subMinutes(5));
        }

        $this->assertSame($few, $this->statementsOf(fn (): array => $this->roster()), 'Eight people cost what three do.');
        $this->assertSame(['abel '.$tag, 'Bram '.$tag, 'Cara '.$tag], array_map(static fn (RosterEntry $entry): string => $entry->person->display_name, $this->mine($this->roster(), $people)));
    }

    public function test_presence_at_an_area_is_one_statement_with_each_persons_last_check(): void
    {
        $building = $this->areaOf($this->area($this->keeper['headers']));
        $room = $this->areaOf($this->area($this->keeper['headers'], $building->public_id));
        $now = CarbonImmutable::now();
        [$one] = $this->member();
        [$two] = $this->member();
        $this->record($one, $room, $now->subMinutes(20));
        $this->record($one, $building, $now->subMinutes(2));
        $this->record($two, $room, $now->subMinutes(3), allowed: false);
        $presence = $this->app->make(AccessPresence::class);

        $statements = $this->statementsOf(fn (): array => $presence->presentAt($building, self::SECONDS, $now->toDateTimeImmutable()));
        $found = array_values(array_filter($presence->presentAt($building, self::SECONDS, $now->toDateTimeImmutable()), static fn (Presence $presence): bool => in_array($presence->person->id, [$one->id, $two->id], true)));

        $this->assertSame(1, $statements);
        $this->assertSame([$one->id], array_map(static fn (Presence $presence): int => $presence->person->id, $found), 'Once, and never for a refused scan.');
        $this->assertEquals($now->subMinutes(2), CarbonImmutable::instance($found[0]->lastCheckAt));
        $this->assertSame($one->display_name, $found[0]->person->display_name);
        $this->assertSame([$one->id], array_map(static fn (Person $person): int => $person->id, $presence->presentAmong([$one, $two], $building, self::SECONDS, $now->toDateTimeImmutable())), 'The other way of reading it agrees.');
    }

    public function test_the_setting_runs_from_a_quarter_of_an_hour_to_a_day_and_starts_at_four_hours(): void
    {
        $store = $this->app->make(SettingsStore::class);
        $declaration = $store->declared(AccessSettings::BUILDING_PRESENCE_SECONDS);
        $this->assertNotNull($declaration);
        $this->assertSame(14400, $declaration->default);
        $set = static fn (int $value): SettingView|Refusal => DB::transaction(static fn (): SettingView|Refusal => $store->set($declaration, $value));

        foreach ([899, 86401] as $value) {
            $this->assertInstanceOf(Refusal::class, $set($value), (string) $value);
        }
        // The run's database keeps settings: the last one set is the default.
        foreach ([900, 86400, AccessSettings::DEFAULT_BUILDING_PRESENCE_SECONDS] as $value) {
            $this->assertInstanceOf(SettingView::class, $set($value), (string) $value);
        }
        $this->app->make(StoredSettings::class)->refresh();
    }

    /**
     * The roster now.
     *
     * @return list<RosterEntry>
     */
    private function roster(): array
    {
        return $this->app->make(BuildingRoster::class)->at(CarbonImmutable::now()->toDateTimeImmutable());
    }

    /**
     * The entries of a roster that are of these people, in the roster's order: other tests of the run
     * leave records of their own.
     *
     * @param  list<RosterEntry>  $roster  The roster.
     * @param  list<Person>  $people  The people.
     * @return list<RosterEntry>
     */
    private function mine(array $roster, array $people): array
    {
        $keys = array_map(static fn (Person $person): int => $person->id, $people);

        return array_values(array_filter($roster, static fn (RosterEntry $entry): bool => in_array($entry->person->id, $keys, true)));
    }

    /**
     * The entries of a roster by their person's row key, in the order the people were made.
     *
     * @param  list<RosterEntry>  $roster  The entries.
     * @return array<int, RosterEntry>
     */
    private function byPerson(array $roster): array
    {
        $by = [];
        foreach ($roster as $entry) {
            $by[$entry->person->id] = $entry;
        }
        ksort($by);

        return $by;
    }

    /**
     * How many statements some work sends.
     *
     * @param  \Closure(): mixed  $work  The work.
     */
    private function statementsOf(\Closure $work): int
    {
        $before = $this->statements;
        $work();

        return $this->statements - $before;
    }

    /**
     * A person, current in the agreement and every agreement the areas at the top list, with a badge: a member in good standing unless asked.
     *
     * @param  ?\DateTimeImmutable  $born  Their date of birth; an adult's when null.
     * @param  bool  $signs  Whether they are current in those agreements.
     * @param  bool  $member  Whether they are a member in good standing.
     * @return array{0: Person, 1: string} The person and a code of their badge.
     */
    private function member(?\DateTimeImmutable $born = null, bool $signs = true, bool $member = true): array
    {
        $person = $this->person('Sample Person '.$this->ids->next()->value, $born);
        if ($member) {
            $this->app->make(MembershipFixture::class)->inGoodStanding(holder: $person);
        }
        if ($signs) {
            $this->app->make(SignedAgreementFixture::class)->current($person);
        }

        return [$person, $this->app->make(BadgeCodes::class)->codeOf($person)];
    }

    /**
     * A person on record with a name.
     *
     * @param  string  $name  Their display name.
     * @param  ?\DateTimeImmutable  $born  Their date of birth; an adult's when null.
     */
    private function person(string $name, ?\DateTimeImmutable $born = null): Person
    {
        $id = $this->ids->next()->value;

        return $this->app->make(PersonRecords::class)->create(new NewPerson($name, $born ?? CarbonImmutable::now()->subYears(40)->toDateTimeImmutable(), "person-{$id}@example.org"));
    }

    /**
     * An access record of a check at a place and a moment, as the access check writes one.
     *
     * @param  Person  $person  Whose credential it was.
     * @param  Tool|Area  $place  Where.
     * @param  CarbonImmutable  $at  When.
     * @param  bool  $allowed  Whether it allowed.
     */
    private function record(Person $person, Tool|Area $place, CarbonImmutable $at, bool $allowed = true): void
    {
        DB::transaction(static function () use ($person, $place, $at, $allowed): void {
            (new AccessRecord([
                'action' => AccessAction::Start,
                'person_id' => $person->id,
                'credential_type' => AccessCredentialType::Badge,
                'allowed' => $allowed,
                'reason' => $allowed ? null : AccessReason::NoMembership,
                'checked_at' => $at,
                'tool_id' => $place instanceof Tool ? $place->id : null,
                'area_id' => $place instanceof Area ? $place->id : null,
                'agreements_not_asked' => false,
            ]))->save();
        });
    }

    /**
     * A reader added, set up and located at a tool or an area: its key.
     *
     * @param  string  $type  `tool` or `area`.
     * @param  string  $placeId  The place.
     */
    private function readerAt(string $type, string $placeId): string
    {
        $reader = $this->reader($this->keeper['headers']);
        $this->locate($this->keeper['headers'], $reader['id'], $type, $placeId)->assertStatus(200);

        return $reader['key'];
    }

    /**
     * Check a code with start, as a reader does.
     *
     * @param  string  $code  What was scanned.
     * @param  string  $key  The reader's key.
     * @return TestResponse<Response>
     */
    private function scan(string $code, string $key): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/access/check', ['credential' => $code, 'action' => 'start'], $this->withKey($key))->assertStatus(200);
    }

    /**
     * An area by its id.
     *
     * @param  string  $id  The id.
     */
    private function areaOf(string $id): Area
    {
        return (new Area)->newQuery()->where('public_id', $id)->firstOrFail();
    }

    /**
     * A tool by its id.
     *
     * @param  string  $id  The id.
     */
    private function toolOf(string $id): Tool
    {
        return (new Tool)->newQuery()->where('public_id', $id)->firstOrFail();
    }
}
