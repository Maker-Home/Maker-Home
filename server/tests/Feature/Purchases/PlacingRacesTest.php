<?php

declare(strict_types=1);

namespace Tests\Feature\Purchases;

use App\Enums\Purchases\PurchaseState;
use App\Models\Ledger\Payment;
use App\Services\Purchases\Purchases;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Purchases\ConcurrentLockHolder;

/**
 * A placing that meets another session (docs/design.md PAY-2; decision 11 of the plan): a placing that the
 * database ends as a deadlock's victim is not final, and is placed on its next try, with one payment.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class PlacingRacesTest extends PurchasesTestCase
{
    public function test_a_placing_chosen_as_a_deadlock_s_victim_is_placed(): void
    {
        $log = $this->recordedLog();
        $started = $this->purchases->made([1800]);
        $tail = bin2hex(random_bytes(4));
        $first = 'test.placing.first-'.$tail;
        $second = 'test.placing.second-'.$tail;
        $this->type->locksInTurn = [$first, $second];
        $process = proc_open([PHP_BINARY, '-r', ConcurrentLockHolder::command(DB::connection()->getDatabaseName(), $first, $second)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
        $this->assertIsResource($process);
        $this->assertSame("ready\n", fgets($pipes[1]), 'The other session did not get ready.');

        [$id] = $this->pay($started);

        $answer = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($process), "The other session failed: {$answer} {$errors}");
        $this->assertSame("done\n", $answer);
        $this->assertSame(PurchaseState::Completed, $this->app->make(Purchases::class)->stateOf($this->stand($started)));
        $this->assertSame([2, 1], [$this->type->tries, $this->type->places]);
        $this->assertSame(1, $this->stored(Payment::class)->where('reference', $this->checkoutOf($id)->charge_reference)->count());
        $failed = array_values(array_filter($log->entries(), static fn (array $entry): bool => $entry['level'] === 'error' && ($entry['context']['purchaseId'] ?? null) === $started->view->purchase->public_id));
        $this->assertCount(1, $failed);
        $this->assertSame('40P01', $failed[0]['context']['sqlState'] ?? null, 'The deadlock is named by its state.');
    }
}
