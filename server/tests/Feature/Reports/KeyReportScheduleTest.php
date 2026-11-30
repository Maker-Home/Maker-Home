<?php

declare(strict_types=1);

namespace Tests\Feature\Reports;

use App\Console\Commands\Test\FrontendCredentials;
use App\Enums\ActorType;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Enums\Reports\ExportPath;
use App\Jobs\Reports\SendReportSchedules;
use App\Models\Permissions\RoleGrant;
use App\Models\Reports\Export;
use App\Models\Reports\ReportSchedule;
use App\Services\Audit\MigrationWindow;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Permissions\RoleGrantService;
use App\Services\Reports\ReportSchedules;
use App\Support\ActedBy;
use App\Support\IntegrationKeys\MadeKey;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use Carbon\CarbonImmutable;
use Database\Fixtures\FrontendFixture;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Group;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\IntegrationKeys\KeyColumnChecks;
use Tests\Support\IntegrationKeys\KeysAlone;
use Tests\Support\Reports\SampleReport;

/**
 * An integration key schedules a report (docs/design.md REP-5, REP-7, API-22, AUD-1, AUD-4): a key given
 * the permission to manage schedules makes one, once for a repeat with the same idempotency key, and the
 * schedule names the key as its maker and no person, with the key as its audit entry's actor, and is
 * announced naming the key. It sends while the key stands and holds what the report asks, as the system
 * for nobody, with its run for a place and its export to a role naming the key, and stops once the key is
 * revoked, when it reads as having outlived its maker. The key is given only to a reader who may see
 * integration keys. A key without the permission is refused. A person's schedule names the person, and so
 * does one by a personal token and one by the frontend's key beside a person's token. Until the migration
 * that keeps the key has run, a key is refused and a person's schedule is taken.
 *
 * Its test that sends takes seconds and is in the group slow, which the default run leaves out and a
 * landing runs: `mh test phpunit integration --group slow`.
 */
final class KeyReportScheduleTest extends ReportsTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(CarbonImmutable::now()->startOfDay()->addHours(12));
    }

    public function test_a_key_makes_a_schedule_once_and_it_names_the_key_and_no_person(): void
    {
        $sample = $this->plainSample();
        $made = $this->scheduleKey();
        $place = $this->place();
        $headers = KeysAlone::headers($made);

        $first = $this->create($sample, $place, $headers)->assertStatus(201)->assertHeader('Cache-Control', 'no-store')->assertJsonPath('madeBy', null);
        $second = $this->create($sample, $place, $headers)->assertStatus(201);

        $this->assertSame($first->json(), $second->json(), 'The repeat answers the first.');
        $schedule = $this->stored(ReportSchedule::class)->where('public_id', $first->json('id'))->sole();
        $this->assertSame([null, $made->key->id], [$schedule->made_by_person_id, $schedule->made_by_integration_key_id]);
        $this->assertSame(1, $this->stored(ReportSchedule::class)->where('made_by_integration_key_id', $made->key->id)->count());
        $this->assertSame(['integrationKey', $made->key->public_id, null], $this->actorOf($schedule->public_id));
        $announced = array_values(array_filter($this->hooks->announced, static fn (array $hook): bool => $hook[0] === HookName::ReportScheduleCreated && ($hook[1]['reportScheduleId'] ?? null) === $schedule->public_id));
        $this->assertCount(1, $announced);
        $this->assertArrayHasKey('madeByPersonId', $announced[0][1]);
        $this->assertSame([null, $made->key->public_id], [$announced[0][1]['madeByPersonId'], $announced[0][1]['madeByIntegrationKeyId'] ?? null]);
        KeyColumnChecks::assertHeld($this, $this->app, 'report_schedules', $schedule->id, 'made', $this->people->person()->id);
    }

    #[Group('slow')]
    public function test_a_keys_schedule_sends_while_the_key_stands_naming_the_key_and_stops_once_it_is_revoked(): void
    {
        DB::transaction(static function (): void {
            foreach ((new ReportSchedule)->newQuery()->orderBy('id')->get() as $left) {
                $left->delete();
            }
        });
        $this->useRealActors();
        $this->realNotifier();
        $sample = $this->plainSample();
        $made = $this->scheduleKey([Permission::ReportsReportRunExportPersonalData]);
        $toPlace = (string) $this->create($sample, $this->place(), KeysAlone::headers($made))->assertStatus(201)->json('id');
        $role = $this->role([Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonIdentify, Permission::MembersPersonListView]);
        $holder = $this->people->withSignIn();
        $this->assertInstanceOf(RoleGrant::class, DB::transaction(fn (): object => $this->app->make(RoleGrantService::class)->give($holder, $role, null, ActedBy::system())));
        $toRole = (string) $this->callOperation('POST', '/api/v1/reportSchedules', ['reportKey' => 'peopleList', 'frequency' => 'daily', 'roleId' => $role->public_id], KeysAlone::headers($made))->assertStatus(201)->json('id');
        $this->travel(1)->days();

        $this->runScheduled(SendReportSchedules::class);

        $placeRun = DB::table('report_runs')->where('schedule_public_id', $toPlace)->sole();
        $this->assertSame([null, $made->key->id], [$placeRun->person_id, $placeRun->integration_key_id], 'The run for a place is the key\'s.');
        $export = $this->stored(Export::class)->where('report_schedule', $toRole)->sole();
        $this->assertSame([ExportPath::Schedule, null, $made->key->id], [$export->path, $export->person_id, $export->integration_key_id]);
        $entry = DB::table('audit_entries')->where('record_public_id', $export->public_id)->where('action', 'exported')->sole();
        $this->assertSame([ActorType::System->value, null, ReportSchedules::CAUSE], [$entry->actor_type, $entry->for_person_id, $entry->cause], 'It is sent by the system for nobody.');

        DB::transaction(function () use ($made): void {
            $this->app->make(IntegrationKeyService::class)->revoke($made->key);
        });
        $this->travel(1)->days();
        $this->runScheduled(SendReportSchedules::class);

        $this->assertSame(1, DB::table('report_runs')->where('schedule_public_id', $toPlace)->count(), 'Nothing is sent once the key is revoked.');
        [, $manager] = $this->signedIn([Permission::ReportsReportScheduleCreate, Permission::ReportsReportScheduleDelete, Permission::ReportsReportScheduleView]);
        $outlived = array_column((array) $this->callOperation('GET', '/api/v1/reportSchedules', null, $manager)->assertStatus(200)->json('items'), 'outlivedMaker', 'id');
        $this->assertSame([true, true], [$outlived[$toPlace], $outlived[$toRole]]);
    }

    public function test_the_key_is_given_only_to_a_reader_who_may_see_integration_keys(): void
    {
        $made = $this->scheduleKey();
        $id = (string) $this->create($this->plainSample(), $this->place(), KeysAlone::headers($made))->assertStatus(201)->json('id');
        [, $seeing] = $this->signedIn([Permission::ReportsReportScheduleCreate, Permission::ReportsReportScheduleDelete, Permission::ReportsReportScheduleView, Permission::SystemIntegrationKeyView]);
        [, $unseeing] = $this->signedIn([Permission::ReportsReportScheduleCreate, Permission::ReportsReportScheduleDelete, Permission::ReportsReportScheduleView]);

        $seen = array_column((array) $this->callOperation('GET', '/api/v1/reportSchedules', null, $seeing)->assertStatus(200)->json('items'), null, 'id');
        $unseen = array_column((array) $this->callOperation('GET', '/api/v1/reportSchedules', null, $unseeing)->assertStatus(200)->json('items'), null, 'id');

        $this->assertSame($made->key->public_id, $seen[$id]['madeByIntegrationKey']['id'] ?? null);
        $this->assertSame($made->key->public_id, $unseen[$id]['madeByIntegrationKey']['id'] ?? null, 'A caller who may not read keys is given the key that made it.');
        $this->assertNull($unseen[$id]['madeBy']);
    }

    public function test_a_key_without_the_permission_is_refused_and_nothing_is_made(): void
    {
        $made = KeysAlone::make($this->app, $this->people, [Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonIdentify, Permission::MembersPersonListView]);

        $this->create($this->plainSample(), $this->place(), KeysAlone::headers($made))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');

        $this->assertSame(0, $this->stored(ReportSchedule::class)->where('made_by_integration_key_id', $made->key->id)->count());
    }

    public function test_a_person_a_personal_token_and_the_frontends_key_beside_a_persons_token_each_name_the_person(): void
    {
        $sample = $this->plainSample();
        $place = $this->place();
        $permissions = [Permission::ReportsReportScheduleCreate, Permission::ReportsReportScheduleDelete, Permission::ReportsReportScheduleView, Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonIdentify, Permission::MembersPersonListView];
        [$admin, $as] = $this->signedIn($permissions);
        [$owner] = $this->signedIn($permissions);
        [, $token] = $this->signedInWithPersonalToken(person: $owner);
        $given = FrontendCredentials::fresh();
        $this->app->make(FrontendFixture::class)->registered($given->clientId, $given->clientSecret, $given->frontendKey, 'https://frontend-'.bin2hex(random_bytes(4)).'.example.org/signIn/return');
        [$beside, $besideHeaders] = $this->signedIn($permissions);

        $byPerson = (string) $this->create($sample, $place, [...$as, 'Idempotency-Key' => $this->ids->next()->value])->assertStatus(201)->json('id');
        $byToken = (string) $this->create($sample, $place, [...$token, 'Idempotency-Key' => $this->ids->next()->value])->assertStatus(201)->json('id');
        $byFrontend = (string) $this->create($sample, $place, [...$besideHeaders, 'MH-Integration-Key' => $given->frontendKey, 'Idempotency-Key' => $this->ids->next()->value])->assertStatus(201)->json('id');

        $this->assertSame([$admin->id, null], $this->makersOf($byPerson));
        $this->assertSame([$owner->id, null], $this->makersOf($byToken));
        $this->assertSame([$beside->id, null], $this->makersOf($byFrontend));
    }

    public function test_while_the_column_is_pending_a_key_is_refused_and_a_persons_schedule_is_taken(): void
    {
        $sample = $this->plainSample();
        $place = $this->place();
        $made = $this->scheduleKey();
        [$admin, $as] = $this->signedIn([Permission::ReportsReportScheduleCreate, Permission::ReportsReportScheduleDelete, Permission::ReportsReportScheduleView, Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonIdentify, Permission::MembersPersonListView]);
        DB::beginTransaction();
        try {
            $this->app->make(MigrationWindow::class)->during(static function (): void {
                DB::statement('ALTER TABLE report_schedules DROP COLUMN made_by_integration_key_id');
            });
            $this->app->instance(KeyColumns::class, new KeyColumns($this->app->make(ConnectionResolverInterface::class)));

            $this->create($sample, $place, KeysAlone::headers($made))->assertStatus(503)->assertJsonPath('error.code', 'unavailable');
            $byPerson = (string) $this->create($sample, $place, [...$as, 'Idempotency-Key' => $this->ids->next()->value])->assertStatus(201)->json('id');

            $this->assertSame($admin->id, $this->stored(ReportSchedule::class)->where('public_id', $byPerson)->sole()->made_by_person_id);
        } finally {
            DB::rollBack();
            $this->app->forgetInstance(KeyColumns::class);
        }
    }

    /**
     * A report of the test's own that holds no personal data.
     */
    private function plainSample(): SampleReport
    {
        return $this->sample(static fn (ReportQuery $query): array => [new ReportRowValues(null, ['group' => 'a', 'count' => 1])], Permission::MembersPersonListView, personal: false);
    }

    /**
     * A key given the permission to manage schedules and what the samples ask.
     *
     * @param  list<Permission>  $more  What else it is given.
     */
    private function scheduleKey(array $more = []): MadeKey
    {
        return KeysAlone::make($this->app, $this->people, [Permission::ReportsReportScheduleCreate, Permission::ReportsReportScheduleDelete, Permission::ReportsReportScheduleView, Permission::ReportsReportView, Permission::ReportsReportRunCreate, Permission::ReportsReportRunView, Permission::MembersPersonIdentify, Permission::MembersPersonListView, Permission::MembersPersonView, ...$more]);
    }

    /**
     * A shared place at a message transport of the test's own that posts to one.
     *
     * @return array{pluginId: string, place: string}
     */
    private function place(): array
    {
        return ['pluginId' => $this->transport()->id->value, 'place' => 'placeholderChannel'.$this->ids->next()->value];
    }

    /**
     * Schedule a report to a place, daily, through the API.
     *
     * @param  SampleReport  $sample  The report.
     * @param  array{pluginId: string, place: string}  $place  The place.
     * @param  array<string, string>  $headers  The headers.
     * @return TestResponse<Response>
     */
    private function create(SampleReport $sample, array $place, array $headers): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/reportSchedules', ['reportKey' => $sample->key(), 'frequency' => 'daily', 'place' => $place], $headers);
    }

    /**
     * The actor of a record's newest audit entry: its type, its key and its person.
     *
     * @param  string  $recordId  The record's public id.
     * @return array{0: mixed, 1: mixed, 2: mixed}
     */
    private function actorOf(string $recordId): array
    {
        $entry = DB::table('audit_entries')->where('record_public_id', $recordId)->orderByDesc('sequence')->first();
        $this->assertNotNull($entry);

        return [$entry->actor_type, $entry->actor_integration_key_id, $entry->actor_person_id];
    }

    /**
     * Who a schedule records as its maker: the person and the key.
     *
     * @param  string  $scheduleId  The schedule's public id.
     * @return array{0: ?int, 1: ?int}
     */
    private function makersOf(string $scheduleId): array
    {
        $schedule = $this->stored(ReportSchedule::class)->where('public_id', $scheduleId)->sole();

        return [$schedule->made_by_person_id, $schedule->made_by_integration_key_id];
    }
}
