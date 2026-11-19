<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Models\Items\ItemUnit;
use App\Models\Items\RecurringItem;
use App\Models\Payments\Charge;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Items\ConcurrentItemTake;
use Tests\Support\Items\ConcurrentItemUnitChange;

/**
 * Takes of an extra item sent together (docs/design.md SVC-2, SVC-10; decision 11 of the plan): each
 * runs in a process of its own, released together from a gate, so they truly meet. Of two people taking
 * the last unit, the lock on the item's row lets one hold it and order its charge, and the other is
 * refused that no unit is free before any charge of theirs is ordered; a unit retired as it is taken is
 * either held or retired, never both; and of two takes of the same item by one person, the second waits on
 * the lock and is refused while the first one's charge is under way, so one charge is ordered.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class RecurringItemRacesTest extends RecurringItemsTestCase
{
    public function test_two_people_taking_the_last_unit_at_once_one_gets_it_and_the_other_is_refused_before_any_charge(): void
    {
        $item = $this->items->item();
        $unit = $this->items->unit($item);
        $term = $this->yearly($item);
        $first = $this->member();
        $second = $this->member();
        $gate = 'test.gate:itemTake-'.bin2hex(random_bytes(4));

        $answers = $this->runTogether($gate, [
            ConcurrentItemTake::command($first->public_id, $term->public_id, self::CURRENCY, $this->folders->root, $gate),
            ConcurrentItemTake::command($second->public_id, $term->public_id, self::CURRENCY, $this->folders->root, $gate),
        ]);

        $sorted = $answers;
        sort($sorted);
        $this->assertSame(['noUnitFree', 'taken'], $sorted);
        $holding = $this->stored(RecurringItem::class)->where('item_unit_id', $unit->id)->sole();
        $winner = $answers[0] === 'taken' ? $first : $second;
        $loser = $answers[0] === 'taken' ? $second : $first;
        $this->assertSame($winner->id, $holding->holder_person_id);
        $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $winner->id)->count());
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $loser->id)->count());
        $this->assertSame(0, $this->stored(RecurringItem::class)->where('holder_person_id', $loser->id)->count());
        DB::table('jobs')->where('payload', 'like', '%'.$holding->public_id.'%')->delete();
    }

    public function test_two_takes_of_the_same_item_by_one_person_at_once_end_in_one_charge(): void
    {
        $member = $this->member();
        $term = $this->yearly($this->items->item(numbered: false));
        $gate = 'test.gate:itemTakeTwice-'.bin2hex(random_bytes(4));

        $answers = $this->runTogether($gate, [
            ConcurrentItemTake::command($member->public_id, $term->public_id, self::CURRENCY, $this->folders->root, $gate),
            ConcurrentItemTake::command($member->public_id, $term->public_id, self::CURRENCY, $this->folders->root, $gate),
        ]);

        sort($answers);
        $this->assertSame(['paymentUnderWay', 'taken'], $answers);
        $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $member->id)->count());
        $holding = $this->stored(RecurringItem::class)->where('holder_person_id', $member->id)->sole();
        DB::table('jobs')->where('payload', 'like', '%'.$holding->public_id.'%')->delete();
    }

    public function test_a_unit_retired_as_it_is_taken_is_held_or_retired_and_never_both(): void
    {
        $item = $this->items->item();
        $unit = $this->items->unit($item);
        $member = $this->member();
        $gate = 'test.gate:itemTakeRetire-'.bin2hex(random_bytes(4));

        [$take, $retire] = $this->runTogether($gate, [
            ConcurrentItemTake::command($member->public_id, $this->yearly($item)->public_id, self::CURRENCY, $this->folders->root, $gate),
            ConcurrentItemUnitChange::command(ConcurrentItemUnitChange::RETIRE, $unit->public_id, '', $gate),
        ]);

        $retired = $this->stored(ItemUnit::class)->whereKey($unit->id)->value('retired_at') !== null;
        $held = $this->stored(RecurringItem::class)->where('item_unit_id', $unit->id)->exists();
        $this->assertNotSame($retired, $held, 'A unit is held or retired, never both.');
        $this->assertSame($held ? ['taken', 'unitHeld'] : ['noUnitFree', 'retired'], [$take, $retire]);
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
        $answers = [];
        foreach ($started as [$process, $pipes]) {
            $answer = (string) stream_get_contents($pipes[1]);
            $errors = (string) stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            $this->assertSame(0, proc_close($process), "A process failed: {$answer} {$errors}");
            $this->assertSame('', $errors);
            $answers[] = $answer;
        }

        return $answers;
    }
}
