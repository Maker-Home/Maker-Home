<?php

declare(strict_types=1);

namespace Tests\Feature\ReadIn;

use App\Contracts\People\PersonMerger;
use App\Contracts\People\SignInAddressRepository;
use App\Models\People\Person;
use App\Models\ReadIn\ExternalSale;
use App\Models\ReadIn\ExternalSaleRefund;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\Feature\PaymentReports\PaymentReportsTestCase;
use Tests\Support\ReadIn\ConcurrentExternalSale;

/**
 * Sales a plugin reported, written at the same moment, each in a process of its own (docs/design.md
 * PAY-61, P7, MEM-14): two writes of one sale, released together from a gate, write it once and what was
 * given back of it once, since each takes the sale's named lock before it looks; and a sale written while
 * a merge of its person is under way waits for the merge and names the person it kept.
 *
 * A race, so out of the default run: `mh test phpunit integration --group races`.
 */
#[Group('races')]
final class ExternalSaleRacesTest extends PaymentReportsTestCase
{
    public function test_two_writes_of_one_sale_at_once_write_one_sale_and_one_refund(): void
    {
        $plugin = $this->fakePlugin();
        $this->assertNotNull($plugin->recordId);
        $providerReference = 'PAYRACE'.strtoupper(bin2hex(random_bytes(5)));
        $gate = 'test.gate:externalSale-'.bin2hex(random_bytes(4));
        $gatekeeper = self::connection();
        $gatekeeper->prepare('SELECT pg_advisory_lock(hashtextextended(?, 0))')->execute([$gate]);
        $writers = [];
        for ($started = 0; $started < 2; $started++) {
            $writers[] = $this->start(ConcurrentExternalSale::command($plugin->recordId, $providerReference, 2_000, 500, '', Carbon::now()->subHours(2)->getTimestamp(), $gate));
        }
        foreach ($writers as [, $pipes]) {
            $this->assertSame("ready\n", fgets($pipes[1]), 'A writer did not get ready.');
        }
        $gatekeeper->prepare('SELECT pg_advisory_unlock(hashtextextended(?, 0))')->execute([$gate]);
        $answers = array_map(fn (array $writer): string => $this->finish($writer), $writers);
        sort($answers);

        $this->assertSame(['0 0', '1 1'], $answers, 'One writes the sale and its refund, and the other finds them written.');
        $sale = $this->stored(ExternalSale::class)->where('plugin_id', $plugin->recordId)->where('provider_reference', $providerReference)->sole();
        $this->assertSame([500], $this->stored(ExternalSaleRefund::class)->where('external_sale_id', $sale->id)->pluck('amount')->all());
    }

    public function test_a_sale_written_while_a_merge_of_its_person_is_under_way_names_the_person_kept(): void
    {
        $plugin = $this->fakePlugin();
        $this->assertNotNull($plugin->recordId);
        $merged = $this->people->withSignIn();
        $this->fixture->inGoodStanding(holder: $merged);
        $kept = $this->people->person();
        $address = $this->app->make(SignInAddressRepository::class)->findForPerson($merged)?->value;
        $this->assertIsString($address);
        $providerReference = 'PAYMERGE'.strtoupper(bin2hex(random_bytes(5)));
        $watcher = self::connection();

        DB::beginTransaction();
        try {
            $this->assertInstanceOf(Person::class, $this->app->make(PersonMerger::class)->merge($kept, $merged, $merged));
            $writer = $this->start(ConcurrentExternalSale::command($plugin->recordId, $providerReference, 1_000, 0, $address, Carbon::now()->subHour()->getTimestamp(), 'test.gate:externalSaleMerge-'.bin2hex(random_bytes(4))));
            $this->assertSame("ready\n", fgets($writer[1][1]), 'The writer did not get ready.');
            $waited = $this->waitedForALock($watcher, $writer[1][1]);
            DB::commit();
        } catch (\Throwable $thrown) {
            DB::rollBack();

            throw $thrown;
        }
        $answer = $this->finish($writer);

        $this->assertTrue($waited, "The sale did not wait for the merge: {$answer}");
        $this->assertSame('1 0', $answer);
        $this->assertSame($kept->id, $this->stored(ExternalSale::class)->where('plugin_id', $plugin->recordId)->where('provider_reference', $providerReference)->sole()->person_id, 'The sale names the person the merge kept.');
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
     * Whether a session of the run's database came to wait for a lock within half a minute, looking until
     * one does or the writer prints.
     *
     * @param  \PDO  $watcher  A connection of its own.
     * @param  resource  $output  What the writer prints.
     */
    private function waitedForALock(\PDO $watcher, mixed $output): bool
    {
        $waiting = $watcher->prepare("SELECT count(*) FROM pg_stat_activity WHERE datname = current_database() AND wait_event_type = 'Lock'");
        $deadline = microtime(true) + 30.0;
        while (microtime(true) < $deadline) {
            $waiting->execute();
            if ((int) $waiting->fetchColumn() > 0) {
                return true;
            }
            $read = [$output];
            $none = null;
            if (stream_select($read, $none, $none, 0, 50000) > 0) {
                return false;
            }
        }

        return false;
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
