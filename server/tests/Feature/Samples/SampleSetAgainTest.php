<?php

declare(strict_types=1);

namespace Tests\Feature\Samples;

use App\Contracts\Capabilities\DeliveryReport;
use App\Contracts\Capabilities\DeliveryReports;
use App\Enums\Certifications\CertificationState;
use App\Enums\Integrations\DeliveryReportType;
use App\Enums\People\ContactPointType;
use App\Models\Certifications\Certification;
use App\Models\Certifications\CertificationHolding;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Services\Badges\BadgeEnrollments;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Settings\StoredSettings;
use App\Support\System\SystemSettings;
use App\Support\Tasks\TaskDetails;
use App\Support\Tasks\TaskListDeclarations;
use Carbon\CarbonImmutable;
use Database\Fixtures\AccessBenchFixture;
use Database\Fixtures\CallerFixture;
use Database\Fixtures\LedgerFixture;
use Database\Fixtures\MembershipFixture;
use Database\Fixtures\Samples\CertificationSamples;
use Database\Fixtures\Samples\OrganizationSamples;
use Database\Fixtures\Samples\SampleAgreements;
use Database\Fixtures\Samples\SampleSetWords;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Once;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Badges\PhoneKey;

/**
 * The sample set loaded again, as `mh db load-samples` loads the small set in a test run, and the tests of
 * the set that take seconds: a second load on the same day leaves every task list an admin opens as it was, and
 * a person the set did not make, with their membership, their invoice and their own tasks, is left as
 * they are by a load beside them; the set holds each certification and holdings of them in every state,
 * worked out by the server, and a second load grants nothing more; a load a week on adds only events and
 * paid days; the set names its agreement and a sample member registers for a free public class; the sample
 * member's own list holds her next woodshop class, confirmed, and one further ahead; a load as of a Saturday
 * while the woodshop class is under way, after it, and a Wednesday at noon, weeks on, fills the next classes
 * as the set says; and a second load adds no registration while a load two weeks on fills the new next
 * classes. The quick tests of the set are {@see SampleSetTest}, which runs whole on one load.
 *
 * They take seconds, so they are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
#[Group('slow')]
final class SampleSetAgainTest extends SampleSetTestCase
{
    /** How many days on the set is loaded as of before its next Saturday or Wednesday: after every load of the other tests of this class. */
    private const int DAYS_ON = 14;

    public function test_a_second_load_on_the_same_day_leaves_every_task_list_as_it_was(): void
    {
        // The clock stands still where it is, so a key expected to call every half minute, the sample
        // reader's, does not go quiet between the two reads by the time the load takes.
        $this->freezeTime();
        $before = $this->everyTaskList();

        $this->load();

        $this->assertSame($before, $this->everyTaskList());
    }

    public function test_a_load_beside_a_person_the_set_did_not_make_leaves_them_as_they_are(): void
    {
        // The tests of a run share one database, so the person and what is made of them are rolled back.
        DB::beginTransaction();
        try {
            $this->besideAnOutsider();
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Make a person the set did not make, in a task list of their own, and load the set beside them.
     */
    private function besideAnOutsider(): void
    {
        $membership = $this->asSystem(fn (): Membership => $this->app->make(MembershipFixture::class)->lapsed());
        $outsider = (new Person)->newQuery()->whereKey($membership->person_id)->sole();
        $this->asSystem(function () use ($outsider): void {
            $this->app->make(LedgerFixture::class)->invoice($outsider);
            $this->app->make(BadgeEnrollments::class)->enroll($outsider, PhoneKey::make()->publicKey(), 'A phone of their own');
            $address = (string) DB::table('contact_points')->where('person_id', $outsider->id)->where('type', ContactPointType::Email->value)->value('value');
            DB::transaction(fn (): true => $this->app->make(DeliveryReports::class)->record(new DeliveryReport('outsider-'.$outsider->public_id, DeliveryReportType::Bounced, $address, true, new \DateTimeImmutable)));
        });
        $before = $this->outsider($outsider);
        $this->assertNotEmpty($before['taskLists'], 'The person is on a task list of their own.');

        $this->load();

        $this->assertSame($before, $this->outsider($outsider));
    }

    public function test_the_set_holds_each_certification_and_holdings_in_every_state_and_a_second_load_grants_nothing(): void
    {
        $names = array_column(CertificationSamples::CERTIFICATIONS, 0);
        $certifications = (new Certification)->newQuery()->whereIn('name', $names)->get();
        $this->assertSame(count($names), $certifications->count());
        $named = static fn (string $name): Certification => $certifications->where('name', $name)->sole();
        $this->assertNotNull($named('Router table')->retired_at);
        $this->assertSame('Wood shop', $named('Table saw')->area?->name);
        $this->assertSame(AccessBenchFixture::READER_AREA, $named(CertificationSamples::CERTIFICATIONS['orientation'][0])->area?->name);
        $this->assertNull($named('Laser cutter')->area_id);
        $holdings = array_values((new CertificationHolding)->newQuery()->whereIn('certification_id', $certifications->pluck('id'))->get()->all());
        $service = $this->app->make(CertificationHoldings::class);
        $last = $service->lastGrants($holdings);

        $states = [];
        foreach ($holdings as $holding) {
            $states[] = $service->getStatus($holding, $holding->certification, $last[$holding->id], $service->today())->state;
        }

        foreach (CertificationState::cases() as $state) {
            $this->assertContains($state, $states, "A sample holding stands {$state->value} today.");
        }
        [$exit, $output] = $this->runCommand('mh:db:load-samples');
        $this->assertSame(0, $exit, $output);
        $this->assertSame(count($holdings), (new CertificationHolding)->newQuery()->whereIn('certification_id', $certifications->pluck('id'))->count());
    }

    public function test_a_load_a_week_on_adds_only_events_and_paid_days(): void
    {
        $before = $this->counts();
        $this->travel(7)->days();
        [$exit, $output] = $this->runCommand('mh:db:load-samples');

        $this->assertSame(0, $exit, $output);
        $after = $this->counts();
        $changed = array_keys(array_filter($after, static fn (int $count, string $table): bool => $count !== ($before[$table] ?? 0), ARRAY_FILTER_USE_BOTH));
        $this->assertGreaterThan($before['events'], $after['events'], 'The events of the new week are added.');
        foreach (['people', 'contact_points', 'memberships', 'households', 'areas', 'event_categories', 'courses', 'course_editable_fields', 'plans', 'agreements', 'agreement_signatures', 'documents', 'items', 'item_units', 'discount_codes', 'saved_views', 'role_grants', 'settings', 'suspensions'] as $table) {
            $this->assertNotContains($table, $changed, "A load a week on changes no {$table}.");
        }
    }

    public function test_the_set_names_its_agreement_and_a_sample_member_registers_for_a_free_public_class(): void
    {
        $this->assertArrayHasKey(SampleAgreements::WAIVER, SampleSetWords::AGREEMENTS);
        $ada = $this->person('Ada');
        $signedIn = $this->asSystem(fn (): array => $this->app->make(CallerFixture::class)->signedIn($ada));
        DB::beginTransaction();
        try {
            $this->asSystem(fn (): int => $this->app->make(OrganizationSamples::class)->settings());
            $this->app->make(StoredSettings::class)->refresh();
            $today = CarbonImmutable::now()->utc();
            $query = '/api/v1/events?coming=true&from='.$today->format('Y-m-d').'&until='.$today->addDays(28)->format('Y-m-d');

            $free = [];
            $cursor = null;
            do {
                Once::flush();
                $response = $this->callOperation('GET', $query.($cursor === null ? '' : '&cursor='.$cursor), headers: $signedIn['headers'])->assertStatus(200);
                foreach ((array) $response->json('items') as $item) {
                    if ($item['whoCanCome']['audience'] === 'everyone' && $item['registration'] === 'here' && ($item['pricingLevels'][0]['memberPrice']['amount'] ?? null) === 0 && $item['yours']['mayRegister'] === true) {
                        $free[] = $item;
                    }
                }
                $cursor = $response->json('nextCursor');
            } while (is_string($cursor));
            $this->assertNotEmpty($free, 'The calendar says the sample member may register for a free public class.');
            $this->assertSame(0, $free[0]['pricingLevels'][0]['memberPrice']['amount']);

            $this->callOperation('POST', '/api/v1/people/'.$ada->public_id.'/eventRegistrations', ['eventId' => $free[0]['id']], [...$signedIn['headers'], 'Idempotency-Key' => 'sample-'.bin2hex(random_bytes(8))])
                ->assertStatus(201)->assertJsonPath('registrations.0.state', 'confirmed')->assertJsonPath('charge', null);
        } finally {
            DB::rollBack();
            $this->app->make(StoredSettings::class)->refresh();
        }
    }

    public function test_the_sample_members_own_list_holds_the_two_and_the_woodshop_one_is_confirmed(): void
    {
        $this->assertHerOwnList();
    }

    /**
     * The moments the set is loaded as of, where the organization is: a Saturday while the woodshop class
     * is under way, the same Saturday after it, and a Wednesday at noon.
     *
     * @return array<string, array{string, int, int}>
     */
    public static function moments(): array
    {
        return [
            'a Saturday while the woodshop class is under way' => ['saturday', 10, 30],
            'a Saturday after the woodshop class' => ['saturday', 14, 30],
            'a Wednesday at noon' => ['wednesday', 12, 0],
        ];
    }

    #[DataProvider('moments')]
    public function test_the_next_classes_are_filled_as_the_set_says_at_any_hour(string $weekday, int $hour, int $minute): void
    {
        $zone = new \DateTimeZone($this->app->make(StoredSettings::class)->text(SystemSettings::ORGANIZATION_TIME_ZONE));
        $moment = CarbonImmutable::now()->setTimezone($zone)->addDays(self::DAYS_ON)->modify('next '.$weekday)->setTime($hour, $minute);
        // The load as of that moment is undone after it, as a load as of each of the next days is.
        DB::beginTransaction();
        try {
            $this->travelTo($moment);
            [$exit, $output] = $this->runCommand('mh:db:load-samples');
            $this->assertSame(0, $exit, $output);

            $this->assertTheNextClassesSeats();
            $this->assertHerOwnList();
            $this->assertHerLaterSeat();
        } finally {
            DB::rollBack();
        }
    }

    public function test_a_second_load_adds_no_registration_and_a_load_two_weeks_on_fills_the_new_next_classes(): void
    {
        $before = DB::table('event_registrations')->count();
        $this->assertGreaterThan(20, $before);
        [$exit, $output] = $this->runCommand('mh:db:load-samples');
        $this->assertSame(0, $exit, $output);
        $this->assertSame($before, DB::table('event_registrations')->count(), 'A second load adds no registration.');
        $firstWoodshop = $this->nextComing('woodshopSafety', [])['id'];

        $this->travel(14)->days();
        [$exit, $output] = $this->runCommand('mh:db:load-samples');

        $this->assertSame(0, $exit, $output);
        $woodshop = $this->nextComing('woodshopSafety', []);
        $this->assertNotSame($firstWoodshop, $woodshop['id']);
        $this->assertSame(3, $woodshop['seats']['left']);
        $this->assertSame('full', $this->nextComing('laserOrientation', [])['seats']['standing']);
    }

    /**
     * Every declared task list's tasks, each as its record and the moment it holds since.
     *
     * @return array<string, list<string>>
     */
    private function everyTaskList(): array
    {
        $taskLists = [];
        foreach ($this->app->make(TaskListDeclarations::class)->all() as $declaration) {
            $taskLists[$declaration->key->value] = array_map(static fn (TaskDetails $detail): string => $detail->recordId->value.'@'.$detail->since->format('U.u'), $declaration->reader()->list());
            sort($taskLists[$declaration->key->value]);
        }

        return $taskLists;
    }

    /**
     * What is on file of a person: their row, their memberships, their invoices, their phones and the
     * tasks about them.
     *
     * @param  Person  $person  The person.
     * @return array<string, mixed>
     */
    private function outsider(Person $person): array
    {
        $taskLists = [];
        foreach ($this->app->make(TaskListDeclarations::class)->all() as $declaration) {
            foreach ($declaration->reader()->list() as $detail) {
                if ($detail->person?->id === $person->id) {
                    $taskLists[] = $declaration->key->value.':'.$detail->recordId->value.'@'.$detail->since->format('U.u');
                }
            }
        }
        sort($taskLists);

        return [
            'person' => (array) DB::table('people')->where('id', $person->id)->first(),
            'contactPoints' => DB::table('contact_points')->where('person_id', $person->id)->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all(),
            'memberships' => DB::table('memberships')->where('person_id', $person->id)->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all(),
            'invoices' => DB::table('invoices')->where('payer_person_id', $person->id)->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all(),
            'phones' => DB::table('badge_enrollments')->where('person_id', $person->id)->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all(),
            'taskLists' => $taskLists,
        ];
    }
}
