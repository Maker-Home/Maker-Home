<?php

declare(strict_types=1);

namespace Tests\Feature\Samples;

use App\Contracts\ActorContext;
use App\Contracts\Memberships\MembershipStandings;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\Catalogue\QueueKey;
use App\Enums\CredentialType;
use App\Enums\Memberships\Standing;
use App\Enums\People\ContactPointType;
use App\Models\People\Person;
use App\Support\Audit\Actor;
use App\Support\Queues\QueueDeclarations;
use App\Support\Queues\QueueFact;
use Database\Fixtures\Samples\ChapterCount;
use Database\Fixtures\Samples\SamplePerson;
use Database\Fixtures\Samples\SampleRoster;
use Database\Fixtures\Samples\SampleSetLoader;
use Database\Fixtures\Samples\SampleSetWords;
use Database\Fixtures\Samples\SampleSize;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;
use Tests\TestRun;

/**
 * The whole sample set, loaded into a database of its own made for this test and dropped after it, and
 * held to the bound a developer waits for: a first load in under three minutes, and a load that adds
 * nothing in under twenty seconds. Its people stand as the set says, worked out by the server.
 *
 * It takes minutes, so the default run leaves it out: `mh test phpunit integration --group sampleSet`.
 */
#[Group('sampleSet')]
final class SampleSetWholeTest extends TestCase
{
    public function test_the_whole_set_loads_in_the_time_a_developer_waits_and_stands_as_it_says(): void
    {
        $name = TestRun::current()->name.'s';
        $guard = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname=postgres',
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $guard->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$name]);
        try {
            [$exit, $output] = $this->runCommand('mh:db:create', ['name' => $name]);
            $this->assertSame(0, $exit, $output);
            $this->assertSame($name, DB::connection()->getDatabaseName());

            $began = hrtime(true);
            $first = $this->load();
            $firstSeconds = (hrtime(true) - $began) / 1e9;
            $began = hrtime(true);
            $second = $this->load();
            $secondSeconds = (hrtime(true) - $began) / 1e9;

            $again = array_filter(array_combine(array_map(static fn (ChapterCount $count): string => $count->chapter, $second), array_map(static fn (ChapterCount $count): int => $count->made, $second)));
            $this->assertSame([], $again, 'A second load makes nothing in any chapter.');
            $this->assertLessThan(180, $firstSeconds);
            $this->assertLessThan(20, $secondSeconds);
            $made = array_combine(array_map(static fn (ChapterCount $count): string => $count->chapter, $first), array_map(static fn (ChapterCount $count): int => $count->made, $first));
            $this->assertSame(151, $made['people'], 'The roster\'s 150 people, and the second sample sign-in.');
            $this->assertEqualsWithDelta(185, $made['events'], 15);
            $this->assertEqualsWithDelta(760, DB::table('invoices')->count(), 60);
            $this->assertEqualsWithDelta(730, DB::table('payments')->count(), 60);
            $this->assertStands();
            $this->assertRegistrations();
            $this->assertQueues();
        } finally {
            DB::disconnect();
            $guard->exec('DROP DATABASE IF EXISTS "'.$name.'" WITH (FORCE)');
        }
    }

    /**
     * The registrations of the whole set: past classes with their history, some canceled in good time and
     * given back what they paid, one canceled late, and a young person registered with their guardian.
     */
    private function assertRegistrations(): void
    {
        $past = DB::table('event_registrations')->whereExists(static fn (Builder $meetings): Builder => $meetings->from('event_meetings')->whereColumn('event_meetings.event_id', 'event_registrations.event_id')->where('event_meetings.ends_at', '<', now()))->count();
        $this->assertGreaterThan(30, $past);
        $this->assertGreaterThan(0, DB::table('event_registrations')->where('cancel_reason', SampleSetWords::REASONS['canceledEarly'])->count());
        $this->assertSame(1, DB::table('event_registrations')->where('cancel_reason', SampleSetWords::REASONS['canceledLate'])->count());
        $this->assertGreaterThan(0, DB::table('refunds')->where('reason', SampleSetWords::REASONS['refunded'])->count(), 'What was paid for a registration canceled in good time is given back.');
        $together = DB::table('event_registrations as child')->join('guardianships', 'guardianships.person_id', '=', 'child.person_id')
            ->join('event_registrations as guardian', static fn (JoinClause $join): JoinClause => $join->on('guardian.event_id', '=', 'child.event_id')->on('guardian.person_id', '=', 'guardianships.guardian_person_id'))
            ->whereNull('child.canceled_at')->count();
        $this->assertGreaterThan(0, $together, 'A young person is registered with their guardian.');
    }

    /**
     * The work the whole set leaves in each queue an admin opens, counted of the set's own people, keys
     * and counts.
     */
    private function assertQueues(): void
    {
        $samples = DB::table('contact_points')->where('type', ContactPointType::Email->value)->where('value', 'like', '%.sample@'.SampleSetWords::EMAIL_DOMAIN)->pluck('person_id')->all();
        // The cases the admins follow, and the two of the month before still open.
        $expected = [
            QueueKey::PaymentsToRecover->value => 5 + 2,
            QueueKey::Disputes->value => 0,
            QueueKey::PaymentsWithNoMember->value => 2,
            QueueKey::ExpiredItems->value => 4,
            QueueKey::GuardianMissing->value => 3,
            QueueKey::Unreachable->value => 3,
        ];
        foreach ($expected as $key => $count) {
            $items = $this->app->make(QueueDeclarations::class)->find(QueueKey::from($key))?->reader()->items() ?? [];
            $about = array_filter($items, static fn (QueueFact $fact): bool => in_array($fact->person?->id, $samples, false));
            $this->assertCount($count, $about, $key);
        }
        $quiet = $this->app->make(QueueDeclarations::class)->find(QueueKey::GoneQuiet)?->reader()->items() ?? [];
        $this->assertCount(2 + 1, $quiet, 'The two quiet keys, and the sample reader\'s, which expects a call every half minute and no reader makes in a load.');
        $security = $this->app->make(QueueDeclarations::class)->find(QueueKey::SecurityEvents)?->reader()->items() ?? [];
        $this->assertCount(2, $security, 'The two runs of wrong passwords.');
    }

    /**
     * Each person of the whole set stands as the set says.
     */
    private function assertStands(): void
    {
        $standings = $this->app->make(MembershipStandings::class);
        $counted = [];
        foreach (SampleRoster::people() as $sample) {
            $key = DB::table('contact_points')->where('type', ContactPointType::Email->value)->where('value', $sample->email())->value('person_id');
            $person = (new Person)->newQuery()->whereKey((int) $key)->sole();
            $expected = match (true) {
                $sample->suspended => Standing::Suspended,
                $sample->assignment === SamplePerson::TO_BE_PAID => Standing::Pending,
                $sample->standing === SamplePerson::GOOD, $sample->standing === SamplePerson::ASSIGNED, $sample->household !== null && $sample->standing === null => null,
                $sample->standing === SamplePerson::GRACE => Standing::Grace,
                $sample->standing === SamplePerson::LAPSED => Standing::Lapsed,
                $sample->standing === SamplePerson::PENDING => Standing::Pending,
                default => false,
            };
            $standing = $standings->personNow($person)->standing;
            if ($expected === false) {
                $this->assertNull($standing, $sample->name());
            } elseif ($expected !== null) {
                $this->assertSame($expected, $standing, $sample->name());
            }
            $counted[$standing->value ?? 'none'] = ($counted[$standing->value ?? 'none'] ?? 0) + 1;
        }
        $this->assertSame(3, $counted[Standing::Suspended->value] ?? 0);
        // A household's people stand with its membership: one household each in grace and lapsed. The two
        // assigned a membership to be paid wait on its first term, beside the four whose joining is not finished.
        $this->assertSame(83, $counted[Standing::Good->value] ?? 0);
        $this->assertSame(8 + 2, $counted[Standing::Grace->value] ?? 0);
        $this->assertSame(10 + 2, $counted[Standing::Lapsed->value] ?? 0);
        $this->assertSame(4 + 2, $counted[Standing::Pending->value] ?? 0);
        $this->assertSame(36, $counted['none'] ?? 0);
    }

    /**
     * Load the whole set as the command does.
     *
     * @return list<ChapterCount>
     */
    private function load(): array
    {
        return $this->app->make(ActorContext::class)->actingAs(
            new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: 'sampleData'),
            fn (): array => $this->app->make(SampleSetLoader::class)->load(SampleSize::whole()),
        );
    }
}
