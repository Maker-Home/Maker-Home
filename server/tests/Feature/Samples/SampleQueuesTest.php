<?php

declare(strict_types=1);

namespace Tests\Feature\Samples;

use App\Contracts\ActorContext;
use App\Contracts\Capabilities\DeliveryReport;
use App\Contracts\Capabilities\DeliveryReports;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\Catalogue\QueueKey;
use App\Enums\CredentialType;
use App\Enums\Integrations\DeliveryReportType;
use App\Enums\People\ContactPointType;
use App\Models\Areas\Area;
use App\Models\Memberships\Membership;
use App\Models\People\Person;
use App\Services\Areas\Areas;
use App\Services\Badges\BadgeEnrollments;
use App\Services\Settings\StoredSettings;
use App\Services\SignIn\SigningKeys;
use App\Support\Areas\AreaChange;
use App\Support\Audit\Actor;
use App\Support\Queues\QueueDeclarations;
use App\Support\Queues\QueueFact;
use App\Support\Registrations\RegistrationSettings;
use Database\Fixtures\LedgerFixture;
use Database\Fixtures\MembershipFixture;
use Database\Fixtures\Samples\SampleAgreements;
use Database\Fixtures\Samples\SampleRoster;
use Database\Fixtures\Samples\SampleSetWords;
use Database\Fixtures\SettingFixture;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\ApiTestCase;
use Tests\Support\Badges\PhoneKey;

/**
 * The work the small sample set leaves in the queues an admin opens (docs/design.md QUE-1 to QUE-4),
 * each item made as the part makes it when the real event comes: a locker given two months ago and never paid for again in Expired services,
 * a bounced address in Unreachable, a payment kept awaiting a
 * decision in Payments with no member, the sample instructor's offer in Offers to teach, a sample member's application in Instructor applications, two keys that never called in Gone quiet, and two runs of wrong
 * passwords in Security events. A second load on the same day leaves every queue as it was, and a person
 * the set did not make, with their membership, their invoice and their own queue items, is left as they
 * are by a load beside them. A load over an older load whose rooms are not there makes them and goes on.
 *
 * Its tests that take seconds are in the group slow, which the default run leaves out and a landing runs:
 * `mh test phpunit integration --group slow`.
 */
final class SampleQueuesTest extends ApiTestCase
{
    /** How many addresses this class has handed out. */
    private static int $addresses = 0;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $keys = $this->app->make(SigningKeys::class);
        if (! $keys->exist()) {
            $keys->make();
        }
        $this->withServerVariables(['REMOTE_ADDR' => '2001:db8:5f:'.dechex(++self::$addresses).'::1']);
        $this->asSystem(fn (): array => $this->app->make(SettingFixture::class)->set(RegistrationSettings::WAIVER_AGREEMENT, $this->app->make(SampleAgreements::class)->waiver()->public_id));
        $this->app->make(StoredSettings::class)->refresh();
        $this->load();
    }

    public function test_each_queue_holds_the_items_the_small_set_leaves(): void
    {
        $about = fn (QueueKey $key, string $firstName): bool => array_filter($this->items($key), fn (QueueFact $fact): bool => $fact->person?->id === $this->person($firstName)->id) !== [];

        $this->assertTrue($about(QueueKey::ExpiredItems, 'Cora'), 'The locker given two months ago has expired with its unit held.');
        $this->assertTrue($about(QueueKey::Unreachable, $this->firstName(104)), 'The address with no number beside it bounced for good.');
        $this->assertTrue($about(QueueKey::PaymentsWithNoMember, 'Dev'), 'A payment of the member is kept awaiting a decision.');
        $this->assertTrue($about(QueueKey::InstructorRequests, SampleRoster::people()[2]->firstName), 'The sample member who teaches the class after next asks for it to be moved a week on.');
        $this->assertTrue($about(QueueKey::TeachingOffers, SampleRoster::people()[0]->firstName), 'The sample member who signs in offers to teach a course that needs a teacher.');
        $this->assertTrue($about(QueueKey::InstructorApplications, SampleRoster::people()[3]->firstName), 'A sample member who signs in applies to teach a course that needs more instructors.');
        $keys = DB::table('integration_keys')->whereIn('name', SampleSetWords::QUIET_KEYS)->whereNull('revoked_at')->pluck('public_id')->all();
        $quiet = array_filter($this->items(QueueKey::GoneQuiet), static fn (QueueFact $fact): bool => in_array($fact->recordId->value, $keys, true));
        $this->assertCount(2, $quiet, 'Both keys expected to call every day have not called for ten days.');
        $this->assertGreaterThanOrEqual(2, count($this->items(QueueKey::SecurityEvents)), 'Two runs of wrong passwords are counted past the alert.');
    }

    #[Group('slow')]
    public function test_a_second_load_on_the_same_day_leaves_every_queue_as_it_was(): void
    {
        // The clock stands still where it is, so a key expected to call every half minute, the sample
        // reader's, does not go quiet between the two reads by the time the load takes.
        $this->freezeTime();
        $before = $this->everyQueue();

        $this->load();

        $this->assertSame($before, $this->everyQueue());
    }

    #[Group('slow')]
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
     * Make a person the set did not make, in a queue of their own, and load the set beside them.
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
        $this->assertNotEmpty($before['queues'], 'The person is in a queue of their own.');

        $this->load();

        $this->assertSame($before, $this->outsider($outsider));
    }

    public function test_a_load_over_an_older_load_whose_rooms_are_not_there_makes_them_and_goes_on(): void
    {
        // The tests of a run share one database, so the older shape and what a load makes of it are
        // rolled back.
        DB::beginTransaction();
        try {
            $this->overAnOlderLoad();
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Make the areas of a load not found by their names, the site and the building among them, and load
     * twice.
     */
    private function overAnOlderLoad(): void
    {
        // The nearest thing a test can make to a load made before the areas' chapter: its rows are no
        // longer found by their names.
        $names = [...array_values(SampleSetWords::EVENT_AREAS), SampleSetWords::SITE, SampleSetWords::BUILDING];
        $this->asSystem(fn (): bool => DB::transaction(function () use ($names): bool {
            $areas = $this->app->make(Areas::class);
            foreach ((new Area)->newQuery()->whereIn('name', $names)->whereNull('retired_at')->get() as $area) {
                self::assertInstanceOf(Area::class, $areas->change($area, new AreaChange($area->name.' of an older load', false, null, false, null)));
            }

            return true;
        }));

        $this->load();

        foreach ($names as $name) {
            $this->assertTrue(DB::table('areas')->where('name', $name)->whereNull('retired_at')->exists(), $name);
        }
        $this->load();
    }

    /**
     * Load the sample set as the command does.
     */
    private function load(): void
    {
        [$exit, $output] = $this->runCommand('mh:db:load-samples');
        $this->assertSame(0, $exit, $output);
    }

    /**
     * The items of one queue now.
     *
     * @param  QueueKey  $key  The queue.
     * @return list<QueueFact>
     */
    private function items(QueueKey $key): array
    {
        $declaration = $this->app->make(QueueDeclarations::class)->find($key);
        $this->assertNotNull($declaration, $key->value);

        return $declaration->reader()->items();
    }

    /**
     * Every declared queue's items, each as its record and the moment it holds since.
     *
     * @return array<string, list<string>>
     */
    private function everyQueue(): array
    {
        $queues = [];
        foreach ($this->app->make(QueueDeclarations::class)->all() as $declaration) {
            $queues[$declaration->key->value] = array_map(static fn (QueueFact $fact): string => $fact->recordId->value.'@'.$fact->since->format('U.u'), $declaration->reader()->items());
            sort($queues[$declaration->key->value]);
        }

        return $queues;
    }

    /**
     * What is on file of a person: their row, their memberships, their invoices, their phones and the
     * queue items about them.
     *
     * @param  Person  $person  The person.
     * @return array<string, mixed>
     */
    private function outsider(Person $person): array
    {
        $queues = [];
        foreach ($this->app->make(QueueDeclarations::class)->all() as $declaration) {
            foreach ($declaration->reader()->items() as $fact) {
                if ($fact->person?->id === $person->id) {
                    $queues[] = $declaration->key->value.':'.$fact->recordId->value.'@'.$fact->since->format('U.u');
                }
            }
        }
        sort($queues);

        return [
            'person' => (array) DB::table('people')->where('id', $person->id)->first(),
            'contactPoints' => DB::table('contact_points')->where('person_id', $person->id)->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all(),
            'memberships' => DB::table('memberships')->where('person_id', $person->id)->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all(),
            'invoices' => DB::table('invoices')->where('payer_person_id', $person->id)->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all(),
            'phones' => DB::table('badge_enrollments')->where('person_id', $person->id)->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all(),
            'queues' => $queues,
        ];
    }

    /**
     * The sample person of a first name.
     *
     * @param  string  $firstName  The first name.
     */
    private function person(string $firstName): Person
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
    private function firstName(int $number): string
    {
        foreach (SampleRoster::people() as $sample) {
            if ($sample->number === $number) {
                return $sample->firstName;
            }
        }
        $this->fail("No sample person is numbered {$number}.");
    }

    /**
     * Run something as the system acting at a developer's request.
     *
     * @template TResult
     *
     * @param  \Closure(): TResult  $work  The work.
     * @return TResult
     */
    private function asSystem(\Closure $work): mixed
    {
        return $this->app->make(ActorContext::class)->actingAs(new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: 'sampleData'), $work);
    }
}
