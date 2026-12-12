<?php

declare(strict_types=1);

namespace Tests\Feature\Samples;

use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\CredentialType;
use App\Enums\People\ContactPointType;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\Registrations\CertificationsOnTheWay;
use App\Services\Settings\StoredSettings;
use App\Services\SignIn\SigningKeys;
use App\Support\Audit\Actor;
use App\Support\Tasks\TaskDetails;
use App\Support\Tasks\TaskListDeclarations;
use Carbon\CarbonImmutable;
use Database\Fixtures\CallerFixture;
use Database\Fixtures\Samples\SampleRoster;
use Database\Fixtures\Samples\SampleSetWords;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Once;
use Tests\ApiTestCase;
use Tests\Support\Database\ClassDatabaseOfItsOwn;

/**
 * The tests of the sample set as `mh db load-samples` loads it in a test run, the small set: each class has
 * a database of its own, and the set is loaded into it before each test, so the class's first test makes
 * the set whole and each later one loads it again over what the earlier ones left. A class whose set is
 * loaded on a machine set up otherwise, as one whose registry lists the development payment plugin, sets
 * the machine up in {@see self::beforeLoad()}.
 *
 * The integration suite deals each test of a class marked slow as a run of its own, with a database and
 * a whole load of its own, and runs any other class whole. So the quick tests of a set are a class not
 * marked slow, which makes the set whole once, and the tests that take seconds are a class of their own,
 * marked slow.
 */
abstract class SampleSetTestCase extends ApiTestCase
{
    use ClassDatabaseOfItsOwn;

    /** How many addresses the classes of these tests have handed out. */
    private static int $addresses = 0;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $keys = $this->app->make(SigningKeys::class);
        if (! $keys->exist()) {
            $keys->make();
        }
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:5a:'.dechex(++self::$addresses).'::1']);
        $this->beforeLoad();
        $this->app->make(StoredSettings::class)->refresh();
        $this->load();
    }

    /**
     * Set the machine up as the class's tests need it before the set is loaded; nothing by default.
     */
    protected function beforeLoad(): void {}

    /**
     * Load the sample set as the command does.
     */
    protected function load(): void
    {
        [$exit, $output] = $this->runCommand('mh:db:load-samples');
        $this->assertSame(0, $exit, $output);
    }

    /**
     * The count of rows of every table.
     *
     * @return array<string, int>
     */
    protected function counts(): array
    {
        $counts = [];
        foreach (DB::select("SELECT table_name FROM information_schema.tables WHERE table_schema = 'public' AND table_type = 'BASE TABLE' ORDER BY table_name") as $row) {
            $table = (string) $row->table_name;
            $counts[$table] = DB::table($table)->count();
        }

        return $counts;
    }

    /**
     * The sample person of a first name.
     *
     * @param  string  $firstName  The first name.
     */
    protected function person(string $firstName): Person
    {
        $email = strtolower($firstName).'.sample@example.org';
        $key = DB::table('contact_points')->where('type', ContactPointType::Email->value)->where('value', $email)->value('person_id');

        return (new Person)->newQuery()->whereKey((int) $key)->sole();
    }

    /**
     * The first name of the sample person of a roster number.
     *
     * @param  int  $number  The roster number.
     */
    protected function firstName(int $number): string
    {
        foreach (SampleRoster::people() as $sample) {
            if ($sample->number === $number) {
                return $sample->firstName;
            }
        }
        $this->fail("No sample person is numbered {$number}.");
    }

    /**
     * The items of one task list now.
     *
     * @param  TaskListKey  $key  The task list.
     * @return list<TaskDetails>
     */
    protected function items(TaskListKey $key): array
    {
        $declaration = $this->app->make(TaskListDeclarations::class)->find($key);
        $this->assertNotNull($declaration, $key->value);

        return $declaration->reader()->list();
    }

    /**
     * The next woodshop class not started has three seats left and the next laser class is full, as a
     * visitor reads them.
     */
    protected function assertTheNextClassesSeats(): void
    {
        $woodshop = $this->nextComing('woodshopSafety', []);
        $laser = $this->nextComing('laserOrientation', []);

        $this->assertSame(3, $woodshop['seats']['left']);
        $this->assertSame('few', $woodshop['seats']['standing']);
        $this->assertSame(0, $laser['seats']['left']);
        $this->assertSame('full', $laser['seats']['standing']);
    }

    /**
     * The sample member's own coming list holds the next woodshop class not started, confirmed, and the
     * last of the coming weeks.
     */
    protected function assertHerOwnList(): void
    {
        $ada = $this->person('Ada');
        $signedIn = $this->asSystem(fn (): array => $this->app->make(CallerFixture::class)->signedIn($ada, secondFactor: false));
        $woodshop = $this->nextComing('woodshopSafety', $signedIn['headers']);

        $mine = $this->comingList($signedIn['headers'], '&mine=true');

        $this->assertGreaterThanOrEqual(2, count($mine), 'The next woodshop class and one further ahead; a load weeks on, in the same run, may add the then next one.');
        $this->assertContains($woodshop['id'], array_column($mine, 'id'));
        $this->assertGreaterThanOrEqual(2, count(array_filter($mine, static fn (array $item): bool => $item['title'] === SampleSetWords::EVENTS['woodshopSafety']['title'])), 'The next woodshop class and the last of the coming weeks.');
        $this->assertSame('confirmed', $woodshop['yours']['registration']['state']);
        $this->assertNotEmpty(array_filter($this->comingList([], ''), static fn (array $item): bool => $item['title'] === SampleSetWords::EVENTS['laserOrientation']['title']));
    }

    /**
     * The sample member holds a seat, with the certification on its way, in one later class that rests on
     * her woodshop seat, wherever the calendar holds a class of that row starting after her next woodshop
     * class ends, and in none where it holds none. The set plans that row's classes four weeks apart, on a
     * Sunday, and plans four weeks ahead, so on the Saturday before one of them, from the start of that
     * day's woodshop class to the end of the day, her next woodshop class is a week on, after it, and the
     * set holds no later class of that row for her seat to carry her into.
     */
    protected function assertHerLaterSeat(): void
    {
        $ada = $this->person('Ada');
        $signedIn = $this->asSystem(fn (): array => $this->app->make(CallerFixture::class)->signedIn($ada, secondFactor: false));
        $woodshop = $this->nextComing('woodshopSafety', $signedIn['headers']);
        $ends = array_reduce((array) $woodshop['meetings'], static fn (CarbonImmutable $last, array $meeting): CarbonImmutable => $last->max(CarbonImmutable::parse((string) $meeting['endsAt'])), CarbonImmutable::parse((string) $woodshop['meetings'][0]['startsAt']));
        $title = SampleSetWords::EVENTS[SampleSetWords::RESTS_ON_WOODSHOP]['title'];
        $later = array_column(array_filter($this->comingList($signedIn['headers'], ''), static fn (array $item): bool => $item['title'] === $title && ! isset($item['cancellation']) && CarbonImmutable::parse((string) $item['meetings'][0]['startsAt'])->greaterThan($ends)), 'id');
        $events = DB::table('events')->whereIn('public_id', $later)->pluck('id')->all();
        // The registrations of loads up to now alone: a test that loads a week or two on leaves its own.
        $resting = DB::table('event_registrations')->where('person_id', $ada->id)->whereIn('event_id', $events)->whereNull('canceled_at')->where('certification_on_its_way', true)->where('created_at', '<=', now())->get();

        $this->assertCount(min(1, count($later)), $resting, 'One later registration taken with the certification on its way, where a later class follows her woodshop class.');
        foreach ($resting as $row) {
            $key = (int) $row->id;
            $rows = $this->app->make(CertificationsOnTheWay::class)->restsOn(array_values((new Registration)->newQuery()->whereKey($key)->get()->all()));
            $this->assertCount(1, $rows[$key] ?? [], 'It rests on her woodshop seat.');
        }
    }

    /**
     * The next event of a row of the set that has not started, as a caller reads it on the calendar: the
     * one the load fills as the next coming, so a class under way is passed over.
     *
     * @param  string  $row  The row of the set's events.
     * @param  array<string, string>  $headers  The caller's headers; none for a visitor.
     * @return array<string, mixed>
     */
    protected function nextComing(string $row, array $headers): array
    {
        $now = CarbonImmutable::now();
        $items = array_values(array_filter($this->comingList($headers, ''), static fn (array $item): bool => $item['title'] === SampleSetWords::EVENTS[$row]['title'] && ! isset($item['cancellation']) && CarbonImmutable::parse((string) $item['meetings'][0]['startsAt'])->greaterThan($now)));
        usort($items, static fn (array $one, array $other): int => strcmp((string) $one['meetings'][0]['startsAt'], (string) $other['meetings'][0]['startsAt']));
        $this->assertNotEmpty($items, "A {$row} is coming.");

        return $items[0];
    }

    /**
     * The coming events of the next four weeks, as a caller reads the calendar, every page followed.
     *
     * @param  array<string, string>  $headers  The caller's headers; none for a visitor.
     * @param  string  $more  More of the query.
     * @return list<array<string, mixed>>
     */
    protected function comingList(array $headers, string $more): array
    {
        $today = CarbonImmutable::now()->utc();
        $query = 'from='.$today->format('Y-m-d').'&until='.$today->addDays(28)->format('Y-m-d').'&coming=true'.$more;
        $items = [];
        $cursor = null;
        do {
            Once::flush();
            $response = $this->callOperation('GET', '/api/v1/events?'.$query.($cursor === null ? '' : '&cursor='.$cursor), headers: $headers)->assertStatus(200);
            array_push($items, ...(array) $response->json('items'));
            $cursor = $response->json('nextCursor');
        } while (is_string($cursor));

        return $items;
    }

    /**
     * Run something as the system acting at a developer's request.
     *
     * @template TResult
     *
     * @param  \Closure(): TResult  $work  The work.
     * @return TResult
     */
    protected function asSystem(\Closure $work): mixed
    {
        return $this->app->make(ActorContext::class)->actingAs(new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: 'sampleData'), $work);
    }
}
