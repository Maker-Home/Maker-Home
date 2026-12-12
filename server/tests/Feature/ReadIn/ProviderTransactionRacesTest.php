<?php

declare(strict_types=1);

namespace Tests\Feature\ReadIn;

use App\Models\ReadIn\ProviderTransaction;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\PaymentReports\PaymentReportsTestCase;
use Tests\Support\ReadIn\ConcurrentProviderTransactions;

/**
 * One page of a plugin's transactions, written at the same moment by two processes (docs/design.md PAY-14,
 * P7): released together from a gate, with no run lock between them, they write each transaction once,
 * since the unique key on the plugin and the company's id is the last guard and a row the other wrote
 * first is taken as already written.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class ProviderTransactionRacesTest extends PaymentReportsTestCase
{
    /** How many transactions the page holds. */
    private const int PAGE = 40;

    public function test_two_writes_of_one_page_at_once_write_each_transaction_once(): void
    {
        $plugin = $this->fakePlugin();
        $this->assertNotNull($plugin->recordId);
        $prefix = 'TXRACE'.strtoupper(bin2hex(random_bytes(5))).'-';
        $gate = 'test.gate:providerTransactions-'.bin2hex(random_bytes(4));
        $gatekeeper = self::connection();
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $writers = [];
        for ($started = 0; $started < 2; $started++) {
            $writers[] = $this->start(ConcurrentProviderTransactions::command($plugin->recordId, $prefix, self::PAGE, Carbon::now()->subDays(10)->getTimestamp(), $gate));
        }
        foreach ($writers as [, $pipes]) {
            $this->assertSame("ready\n", fgets($pipes[1]), 'A writer did not get ready.');
        }
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
        $answers = array_map(fn (array $writer): int => (int) $this->finish($writer), $writers);

        $this->assertSame(self::PAGE, array_sum($answers), 'Between them they wrote each transaction once.');
        $this->assertSame(self::PAGE, $this->stored(ProviderTransaction::class)->where('plugin_id', $plugin->recordId)->where('provider_reference', 'like', $prefix.'%')->count());
    }

    /**
     * Start a writer in a process of its own.
     *
     * @param  string  $command  Its `php -r` code.
     * @return array{0: resource, 1: array<int, resource>} The process and its pipes.
     */
    private function start(string $command): array
    {
        $process = proc_open([PHP_BINARY, '-r', $command], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, dirname(__DIR__, 3));
        $this->assertIsResource($process);

        return [$process, $pipes];
    }

    /**
     * Wait for a writer to end, and what it printed, failing the test where it failed.
     *
     * @param  array{0: resource, 1: array<int, resource>}  $writer  The process and its pipes.
     */
    private function finish(array $writer): string
    {
        [$process, $pipes] = $writer;
        $answer = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        $this->assertSame(0, proc_close($process), "A writer failed: {$answer} {$errors}");
        $this->assertSame('', $errors);

        return $answer;
    }

    /**
     * A connection of its own to the run's database.
     */
    private static function connection(): \PDO
    {
        return new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
    }
}
