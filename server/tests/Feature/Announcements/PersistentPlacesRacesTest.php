<?php

declare(strict_types=1);

namespace Tests\Feature\Announcements;

use App\Services\Announcements\PersistentPlaceKeeping;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\FakeActorContext;

/**
 * Two runs of the job that keeps the persistent places at once (docs/design.md MSG-12): a run holds a lock
 * on its own database connection while it works, so a second run, by the schedule, a person's row or by
 * hand, finds it held, calls nothing and writes nothing, and the next run once the lock is let go does the
 * work once. The first run is played by another connection that holds the lock, as a run's process does.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class PersistentPlacesRacesTest extends AnnouncementsTestCase
{
    public function test_a_run_while_another_holds_the_lock_does_nothing_and_the_next_does_the_work_once(): void
    {
        [, $as] = $this->signedIn(self::ADMIN);
        $plugin = $this->keeper();
        $place = $this->board('Welcome');
        $this->announce($as, ['persistentPlaces' => [$this->persistentAt($plugin, $place)]])->assertStatus(201);
        config(['database.connections.anotherRun' => config('database.connections.'.config('database.default'))]);
        $another = DB::connection('anotherRun');
        $another->select('SELECT pg_advisory_lock(hashtextextended(?, 0))', [PersistentPlaceKeeping::LOCK]);

        $run = $this->actors->actingAs(FakeActorContext::job('scheduledJob:announcements.keepPersistentPlaces'), fn (): mixed => $this->app->make(PersistentPlaceKeeping::class)->run());

        $this->assertNull($run, 'A second run at once does nothing.');
        $this->assertSame([[], []], [$this->outbox->persistentReads, $this->outbox->persistentWrites]);
        $this->assertSame('Welcome', $this->outbox->persistent[$place]);
        $another->select('SELECT pg_advisory_unlock(hashtextextended(?, 0))', [PersistentPlaceKeeping::LOCK]);
        $another->disconnect();

        $this->keepPlaces();
        $this->keepPlaces();
        $this->assertCount(1, $this->outbox->persistentWrites, 'Written once.');
        $this->assertNotSame('Welcome', $this->outbox->persistent[$place]);
    }
}
