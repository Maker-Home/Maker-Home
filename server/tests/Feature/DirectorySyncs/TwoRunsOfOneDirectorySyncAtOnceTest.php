<?php

declare(strict_types=1);

namespace Tests\Feature\DirectorySyncs;

use App\Services\DirectorySyncs\DirectorySyncMarks;
use App\Services\DirectorySyncs\DirectorySyncRuns;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Integrations\FakeMessageTransportPlugin;

/**
 * Two runs of one directory sync at once (docs/design.md SLK-4, R305): a run holds a claim on the
 * channel on its own database connection while it works, so a second run, by the schedule, a person's
 * row or by hand, finds it held, leaves the channel and changes nothing, and the next run once the claim
 * is let go does the work once. The first run is played by another connection that holds the claim, as a
 * run's process does.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class TwoRunsOfOneDirectorySyncAtOnceTest extends DirectorySyncsTestCase
{
    public function test_a_run_leaves_a_channel_another_run_is_at_work_on_and_the_next_does_the_work_once(): void
    {
        $chat = $this->keeper();
        $role = $this->role();
        $joining = $this->people->person();
        $this->grantRoleTo($joining, $role);
        $joiningAccount = $this->tieChat($joining, $chat);
        $leaving = $this->tieChat($this->people->person(), $chat);
        $channelId = $this->channelId([FakeMessageTransportPlugin::OWN_ACCOUNT, $leaving]);
        $channel = $this->synced($chat, $channelId, $role);
        config(['database.connections.anotherRun' => config('database.connections.'.config('database.default'))]);
        $another = DB::connection('anotherRun');
        $another->select('SELECT pg_advisory_lock(hashtextextended(?, 0))', [DirectorySyncRuns::LOCK_PREFIX.$channel->id]);

        $this->assertFalse($this->syncOnce($channel), 'A second run at once leaves the channel.');
        $this->app->make(DirectorySyncRuns::class)->syncAll();

        $this->assertSame(0, $this->kept->additionCalls + $this->kept->removals);
        $this->assertSame([], $this->app->make(DirectorySyncMarks::class)->of([$channel->id]));
        $another->select('SELECT pg_advisory_unlock(hashtextextended(?, 0))', [DirectorySyncRuns::LOCK_PREFIX.$channel->id]);
        $another->disconnect();

        $this->assertTrue($this->syncOnce($channel));
        $this->assertTrue($this->syncOnce($channel));
        $expected = [FakeMessageTransportPlugin::OWN_ACCOUNT, $joiningAccount];
        sort($expected);
        $this->assertSame($expected, $this->membersOf($channelId));
        $this->assertSame(1, $this->kept->additionCalls, 'Added once.');
        $this->assertSame(1, $this->kept->removals, 'Removed once.');
    }
}
