<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Models\Items\ItemWaitlistEntry;
use App\Models\Items\RecurringItem;
use App\Models\Payments\Charge;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Items\ConcurrentItemTake;
use Tests\Support\Items\ConcurrentItemWaitlistAct;

/**
 * The waitlist of an extra item under things sent together (docs/design.md SVC-10): each act runs in a
 * process of its own, released together from a gate, so they truly meet. Of the person offered the last
 * unit and another taking it at once, the person offered holds it and the other is refused before any
 * charge of theirs is ordered; and an offer taken as it runs out is either taken, its entry standing and
 * its offer kept while the charge is on its way, or counted as missed and refused, never both, as the
 * item's lock lets one act at a time.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class ItemWaitlistRacesTest extends ItemWaitlistsTestCase
{
    public function test_the_person_offered_the_last_unit_and_another_taking_it_at_once_the_person_offered_holds_it(): void
    {
        $item = $this->fullItem();
        $offered = $this->member();
        $other = $this->member();
        $entry = $this->joined($item, $offered);
        $unit = $this->items->unit($item);
        $this->assertNotNull($this->fresh($entry)->offer_expires_at);
        $term = $this->yearly($item);
        $gate = 'test.gate:itemOfferTake-'.bin2hex(random_bytes(4));

        $responses = $this->runTogether($gate, [
            ConcurrentItemTake::command($other->public_id, $term->public_id, self::CURRENCY, $this->folders->root, $gate),
            ConcurrentItemTake::command($offered->public_id, $term->public_id, self::CURRENCY, $this->folders->root, $gate),
        ]);

        $this->assertSame(['noUnitFree', 'taken'], $responses);
        $holding = $this->stored(RecurringItem::class)->where('item_unit_id', $unit->id)->sole();
        $this->assertSame($offered->id, $holding->holder_person_id);
        $this->assertNull($this->fresh($entry)->ended_at, 'The entry stands until the take\'s charge has paid it.');
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $other->id)->count());
        DB::table('jobs')->where('payload', 'like', '%'.$holding->public_id.'%')->delete();
    }

    public function test_an_offer_taken_as_it_runs_out_is_taken_or_missed_and_never_both(): void
    {
        $item = $this->fullItem();
        $member = $this->member();
        $entry = $this->joined($item, $member);
        $this->items->unit($item);
        $until = $this->fresh($entry)->offer_expires_at;
        $this->assertNotNull($until);
        $gate = 'test.gate:itemOfferRunsOut-'.bin2hex(random_bytes(4));

        [$take, $run] = $this->runTogether($gate, [
            ConcurrentItemWaitlistAct::command(ConcurrentItemWaitlistAct::TAKE, $member->public_id, $this->yearly($item)->public_id, $until->subMillisecond()->format('U.u'), self::CURRENCY, $this->folders->root, $gate),
            ConcurrentItemWaitlistAct::command(ConcurrentItemWaitlistAct::RUN, '', '', $until->addMillisecond()->format('U.u'), self::CURRENCY, $this->folders->root, $gate),
        ]);

        $this->assertSame('run', $run);
        $stored = $this->fresh($entry);
        $holdings = $this->stored(RecurringItem::class)->where('holder_person_id', $member->id)->count();
        if ($take === 'taken') {
            // Its charge is on its way, so the offer is neither passed nor missed while the charge decides it.
            $this->assertSame([null, 0, 1], [$stored->ended_at, $stored->offers_missed, $holdings]);
        } else {
            $this->assertSame(['offerRanOut', null, 1, 0], [$take, $stored->ended_at, $stored->offers_missed, $holdings]);
        }
        $this->assertSame(1, $this->stored(ItemWaitlistEntry::class)->where('person_id', $member->id)->count());
    }

    /**
     * Run several processes at once, each held at the gate until all are ready, and give what each printed.
     *
     * @param  string  $gate  The session lock each waits at.
     * @param  list<string>  $commands  The `php -r` code of each.
     * @return list<string> In the order of the commands.
     */
    private function runTogether(string $gate, array $commands): array
    {
        $gatekeeper = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $started = [];
        foreach ($commands as $command) {
            $process = proc_open([PHP_BINARY, '-r', $command], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
            $this->assertIsResource($process);
            $started[] = [$process, $pipes];
        }
        foreach ($started as [, $pipes]) {
            $this->assertSame("ready\n", fgets($pipes[1]), 'A process did not get ready.');
        }
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
        $responses = [];
        foreach ($started as [$process, $pipes]) {
            $answer = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "A process failed: {$answer} {$errors}");
            $this->assertSame('', $errors);
            $responses[] = $answer;
        }

        return $responses;
    }
}
