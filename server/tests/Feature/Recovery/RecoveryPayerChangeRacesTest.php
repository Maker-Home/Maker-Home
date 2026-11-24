<?php

declare(strict_types=1);

namespace Tests\Feature\Recovery;

use App\Enums\Catalogue\Permission;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Models\Payments\Charge;
use App\Models\People\Household;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\Recovery\ConcurrentRetry;

/**
 * A change of a household's payer while a retry of its case is ordered (docs/design.md D218, PAY-34): the
 * change holds the household's row in its transaction, as the change of payer does, and the retry, in a
 * process of its own, reads who pays under the household's lock, so it waits for the change and then
 * tries the new payer's saved method, never the former payer's.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class RecoveryPayerChangeRacesTest extends RecoveryTestCase
{
    /** How long the test waits for the retry to wait on the change, in seconds. */
    private const float MOST_WAIT_SECONDS = 20.0;

    public function test_a_retry_ordered_while_the_payer_changes_waits_and_tries_the_new_payer(): void
    {
        $family = $this->fixture->family();
        [$former, $new] = [$family['payer'], $family['adult']];
        ['invoice' => $invoice, 'charge' => $charge] = $this->chargedInvoice($former, 'tryAgainLater', InvoiceLineType::MembershipTerm, $family['membership']->public_id);
        $case = $this->openCase($invoice, $charge);
        $this->savedFake($new, $this->plugin, 'succeeded');
        [$admin] = $this->signedIn([Permission::MoneyInvoicePay, Permission::MoneyCheckoutCreate]);
        $change = $this->connection();
        $change->beginTransaction();
        $change->prepare('UPDATE households SET payer_person_id = ? WHERE id = ?')->execute([$new->id, $family['household']->id]);

        $process = proc_open([PHP_BINARY, '-r', ConcurrentRetry::command($case->public_id, $admin->public_id, self::CURRENCY, $this->folders->root)], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
        $this->assertIsResource($process);
        $this->assertSame("ready\n", fgets($pipes[1]), 'The retry did not get ready.');
        $waited = $this->waitsOnALock($change);
        $change->commit();
        $answer = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($process), "The retry failed: {$answer} {$errors}");
        foreach ($this->stored(Charge::class)->where('origin', PaymentsChargeOrigin::RecoveryRetry->value)->whereIn('person_id', [$former->id, $new->id])->pluck('public_id') as $retry) {
            // The retry's process pushed its job on its own queue, which no test works.
            DB::table('jobs')->where('payload', 'like', '%'.$retry.'%')->delete();
        }

        $this->assertTrue($waited, 'The retry waited for the change of payer.');
        $this->assertSame('', $errors);
        $this->assertSame($new->public_id, $answer, 'The retry tries the new payer, never the former one.');
        $this->assertSame($new->id, $this->stored(Household::class)->whereKey($family['household']->id)->sole()->payer_person_id);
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
}
