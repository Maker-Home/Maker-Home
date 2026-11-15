<?php

declare(strict_types=1);

namespace Tests\Feature\Samples;

use App\Contracts\ActorContext;
use App\Contracts\Memberships\MembershipStandings;
use App\Enums\ActorKind;
use App\Enums\ActorOrigin;
use App\Enums\CredentialKind;
use App\Enums\Memberships\Standing;
use App\Enums\People\ContactPointKind;
use App\Models\People\Person;
use App\Support\Audit\Actor;
use Database\Fixtures\Samples\ChapterCount;
use Database\Fixtures\Samples\SamplePerson;
use Database\Fixtures\Samples\SampleRoster;
use Database\Fixtures\Samples\SampleSetLoader;
use Database\Fixtures\Samples\SampleSize;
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

            $this->assertLessThan(180, $firstSeconds);
            $this->assertLessThan(20, $secondSeconds);
            $this->assertSame(0, array_sum(array_map(static fn (ChapterCount $count): int => $count->made, $second)));
            $made = array_combine(array_map(static fn (ChapterCount $count): string => $count->chapter, $first), array_map(static fn (ChapterCount $count): int => $count->made, $first));
            $this->assertSame(150, $made['people']);
            $this->assertEqualsWithDelta(185, $made['events'], 15);
            $this->assertEqualsWithDelta(690, DB::table('invoices')->count(), 60);
            $this->assertEqualsWithDelta(660, DB::table('payments')->count(), 60);
            $this->assertStands();
        } finally {
            DB::disconnect();
            $guard->exec('DROP DATABASE IF EXISTS "'.$name.'" WITH (FORCE)');
        }
    }

    /**
     * Each person of the whole set stands as the set says.
     */
    private function assertStands(): void
    {
        $standings = $this->app->make(MembershipStandings::class);
        $counted = [];
        foreach (SampleRoster::people() as $sample) {
            $key = DB::table('contact_points')->where('kind', ContactPointKind::Email->value)->where('value', $sample->email())->value('person_id');
            $person = (new Person)->newQuery()->whereKey((int) $key)->sole();
            $expected = match (true) {
                $sample->suspended => Standing::Suspended,
                $sample->standing === SamplePerson::GOOD, $sample->standing === SamplePerson::ASSIGNED, $sample->household !== null && $sample->standing === null => null,
                $sample->standing === SamplePerson::GRACE => Standing::Grace,
                $sample->standing === SamplePerson::LAPSED => Standing::Lapsed,
                $sample->standing === SamplePerson::PAUSED => Standing::Paused,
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
        $this->assertSame(2, $counted[Standing::Suspended->value] ?? 0);
        // A household's people stand with its membership: one household each in grace, lapsed and paused.
        $this->assertSame(80, $counted[Standing::Good->value] ?? 0);
        $this->assertSame(8 + 2, $counted[Standing::Grace->value] ?? 0);
        $this->assertSame(10 + 2, $counted[Standing::Lapsed->value] ?? 0);
        $this->assertSame(4 + 2, $counted[Standing::Paused->value] ?? 0);
        $this->assertSame(4, $counted[Standing::Pending->value] ?? 0);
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
            new Actor(origin: ActorOrigin::Job, kind: ActorKind::System, credentialKind: CredentialKind::None, requestId: null, cause: 'sampleData'),
            fn (): array => $this->app->make(SampleSetLoader::class)->load(SampleSize::whole()),
        );
    }
}
