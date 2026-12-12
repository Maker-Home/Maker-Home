<?php

declare(strict_types=1);

namespace Tests\Feature\Items;

use App\Enums\Ledger\InvoiceLineType;
use App\Models\Items\ItemUnit;
use App\Models\Items\RecurringItem;
use App\Models\Ledger\InvoiceLine;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Items\RecurringItemReader;
use App\Support\Items\ItemTakePrice;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Items\ConcurrentRenewal;

/**
 * Renewals sent together (docs/design.md SVC-4, PAY-16, PAY-33): each runs in a process of its own,
 * released together from a gate, so they truly meet. A renewal and the billing schedule's run for the same
 * paid holding in grace take the schedule's lock of the payer, so one line is raised for those days and
 * never two; a renewal and a take of another item for the same payer both finish; of two renewals of
 * one holding at once, one orders a charge and the other is refused while it is
 * under way; and a renewal and a take each shown free, under the last room on a row of the included
 * units, are each covered or refused `priceChanged`, so nothing is charged that was not shown. A renewal
 * whose payer changes while it waits for its lock asks who may charge of the payer it then reads, so the
 * former payer's call charges the new payer nothing.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class RenewalRacesTest extends IncludedUnitsTestCase
{
    /** How long the test waits for the renewal to wait on the change of payer, in seconds. */
    private const float MOST_WAIT_SECONDS = 20.0;

    public function test_a_renewal_and_the_schedule_s_run_at_once_raise_one_line_for_the_holding(): void
    {
        $holding = $this->inGrace();
        $gate = 'test.gate:renewBill-'.bin2hex(random_bytes(4));

        $responses = $this->runTogether($gate, [
            ConcurrentRenewal::command(ConcurrentRenewal::RENEW, $holding->public_id, self::CURRENCY, $this->folders->root, $gate, shown: $this->shown($holding)),
            ConcurrentRenewal::command(ConcurrentRenewal::BILL, $holding->public_id, self::CURRENCY, $this->folders->root, $gate),
        ]);

        $this->assertContains($responses, [['renewed', 'nothingOwed'], ['recurringItemStillRuns', 'billed']], 'Whichever goes first, the other finds its line.');
        $this->assertSame(1, $this->stored(InvoiceLine::class)->where('for_record', $holding->public_id)->where('type', InvoiceLineType::ItemTerm->value)->count(), 'One line for those days, never two.');
        $this->forget($holding);
    }

    public function test_a_renewal_and_a_take_of_another_item_for_the_same_payer_at_once_both_finish(): void
    {
        $holding = $this->inGrace();
        $other = $this->yearly($this->items->item(numbered: false));
        $gate = 'test.gate:renewTake-'.bin2hex(random_bytes(4));

        $responses = $this->runTogether($gate, [
            ConcurrentRenewal::command(ConcurrentRenewal::RENEW, $holding->public_id, self::CURRENCY, $this->folders->root, $gate, shown: $this->shown($holding)),
            ConcurrentRenewal::command(ConcurrentRenewal::TAKE, $holding->public_id, self::CURRENCY, $this->folders->root, $gate, $other->public_id),
        ]);

        $this->assertSame(['renewed', 'taken'], $responses, 'Neither waits on the other in a circle.');
        $this->assertSame(2, $this->stored(Charge::class)->where('person_id', $holding->payer_person_id)->count());
        $this->forget($holding);
        foreach ($this->stored(RecurringItem::class)->where('holder_person_id', $holding->holder_person_id)->pluck('public_id')->all() as $holdingId) {
            DB::table('jobs')->where('payload', 'like', '%'.(string) $holdingId.'%')->delete();
        }
    }

    public function test_two_renewals_at_once_order_one_charge(): void
    {
        $holding = $this->inGrace();
        $gate = 'test.gate:renewTwice-'.bin2hex(random_bytes(4));

        $responses = $this->runTogether($gate, [
            ConcurrentRenewal::command(ConcurrentRenewal::RENEW, $holding->public_id, self::CURRENCY, $this->folders->root, $gate, shown: $this->shown($holding)),
            ConcurrentRenewal::command(ConcurrentRenewal::RENEW, $holding->public_id, self::CURRENCY, $this->folders->root, $gate, shown: $this->shown($holding)),
        ]);

        sort($responses);
        $this->assertSame(['paymentUnderWay', 'renewed'], $responses);
        $this->assertSame(1, $this->stored(Charge::class)->where('person_id', $holding->payer_person_id)->count());
        $this->forget($holding);
    }

    public function test_a_renewal_and_a_take_each_shown_free_under_the_last_room_at_once_charge_nothing_and_one_is_refused(): void
    {
        $plan = $this->fixture->plan();
        $item = $this->including($plan, 1);
        [$member] = $this->onPlan($plan);
        $unit = $this->stored(ItemUnit::class)->where('item_id', $item->id)->orderBy('id')->firstOrFail();
        $holding = $this->writer()->switchToHere($this->holdings->brought($member, $this->yearly($item), $unit, -1));
        $this->assertSame('0', $this->shown($holding), 'The renewal is shown free, with room on the row.');
        $gate = 'test.gate:shownFree-'.bin2hex(random_bytes(4));

        $responses = $this->runTogether($gate, [
            ConcurrentRenewal::command(ConcurrentRenewal::RENEW, $holding->public_id, self::CURRENCY, $this->folders->root, $gate, shown: '0'),
            ConcurrentRenewal::command(ConcurrentRenewal::TAKE, $holding->public_id, self::CURRENCY, $this->folders->root, $gate, $this->yearly($item)->public_id, '0'),
        ]);

        $this->assertContains($responses, [['renewed', 'priceChanged'], ['priceChanged', 'taken']], 'Whichever goes first takes the room, and the other would charge, so it is refused.');
        $this->assertSame(0, $this->stored(Charge::class)->where('person_id', $member->id)->count(), 'Nothing is charged.');
        $this->assertSame(0, $this->stored(InvoiceLine::class)->where('type', InvoiceLineType::ItemTerm->value)->whereIn('for_record', $this->stored(RecurringItem::class)->where('holder_person_id', $member->id)->pluck('public_id')->all())->count(), 'Nothing is raised.');
        foreach ($this->stored(RecurringItem::class)->where('holder_person_id', $member->id)->get()->all() as $held) {
            $this->forget($held);
        }
    }

    public function test_a_renewal_whose_payer_changes_before_its_lock_checks_the_new_payer_and_charges_nobody(): void
    {
        $holding = $this->inGrace();
        $former = $this->stored(Person::class)->whereKey($holding->payer_person_id)->sole();
        $new = $this->member();
        $shown = $this->shown($holding);
        $change = $this->connection();
        $change->beginTransaction();
        $change->prepare('UPDATE recurring_items SET payer_person_id = ? WHERE id = ?')->execute([$new->id, $holding->id]);
        $gate = 'test.gate:payerChange-'.bin2hex(random_bytes(4));
        $gatekeeper = $this->connection();
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);

        $process = proc_open([PHP_BINARY, '-r', ConcurrentRenewal::command(ConcurrentRenewal::RENEW_AS_PAYER, $holding->public_id, self::CURRENCY, $this->folders->root, $gate, shown: $shown)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
        $this->assertIsResource($process);
        $this->assertSame("ready\n", fgets($pipes[1]), 'The renewal did not get ready.');
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
        $waited = $this->waitsOnALock($change);
        $change->commit();
        $answer = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($process), "The renewal failed: {$answer} {$errors}");
        $this->forget($holding);

        $this->assertTrue($waited, 'The renewal waited for the change of payer.');
        $this->assertSame('', $errors);
        $this->assertSame('permissionMissing', $answer, 'The former payer may not charge the new payer\'s method.');
        $this->assertSame(0, $this->stored(Charge::class)->whereIn('person_id', [$former->id, $new->id])->count(), 'Nobody is charged.');
    }

    /**
     * A paid holding billed here whose last paid day was yesterday, in its item's grace, due today, with no
     * line open, its holder in good standing with a saved method.
     */
    private function inGrace(): RecurringItem
    {
        $member = $this->member();
        $holding = $this->holdings->brought($member, $this->yearly($this->items->item(numbered: false)), null, -1);

        return $this->writer()->switchToHere($holding);
    }

    /**
     * What renewing a holding today would charge, as its read gives it, in minor units: 0 where it is free.
     *
     * @param  RecurringItem  $holding  The holding, renewable today.
     */
    private function shown(RecurringItem $holding): string
    {
        $price = $this->writer()->renewalPrice($this->app->make(RecurringItemReader::class)->view($holding));
        $this->assertInstanceOf(ItemTakePrice::class, $price);

        return (string) ($price->charges() ? $price->line->total()->amount : 0);
    }

    /**
     * Forget the jobs the acts pushed about a holding, so no other test works them.
     *
     * @param  RecurringItem  $holding  The holding.
     */
    private function forget(RecurringItem $holding): void
    {
        DB::table('jobs')->where('payload', 'like', '%'.$holding->public_id.'%')->delete();
    }

    /**
     * A connection of its own to the run's database, outside the framework's.
     */
    private function connection(): \PDO
    {
        return new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
    }

    /**
     * Whether another session of the run's database comes to wait on a lock while the change holds its
     * row, asked again until it does or the time runs out.
     *
     * @param  \PDO  $change  The change's connection, which is not counted.
     */
    private function waitsOnALock(\PDO $change): bool
    {
        $pid = $change->prepare('SELECT pg_backend_pid()');
        $pid->execute();
        $own = (int) $pid->fetchColumn();
        $asked = $this->connection()->prepare('SELECT count(*) FROM pg_locks l JOIN pg_stat_activity a ON a.pid = l.pid WHERE NOT l.granted AND a.datname = current_database() AND l.pid <> ?');
        $until = hrtime(true) + (int) (self::MOST_WAIT_SECONDS * 1e9);
        while (hrtime(true) < $until) {
            $asked->execute([$own]);
            if ((int) $asked->fetchColumn() > 0) {
                return true;
            }
        }

        return false;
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
