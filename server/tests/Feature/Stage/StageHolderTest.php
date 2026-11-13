<?php

declare(strict_types=1);

namespace Tests\Feature\Stage;

use App\Console\Front\E2e\BrowserStage;
use App\Console\Front\E2e\CheckoutStorage;
use App\Console\Front\E2e\StageRunFolder;
use App\Console\Front\E2e\StageState;
use App\Console\Front\E2e\StageStatus;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

/**
 * The stage's holder for real (`mh:test:stage`): a database, two servers and a worker, both apps keeping
 * their storage in the stage's temp directory, then nothing left once the run ends, and nothing written
 * in either app's storage folder in the checkout. Slow and heavy, so in a group of its own that the
 * default run leaves out (server/phpunit.xml); `mh test stage` runs it.
 */
#[Group('stage')]
final class StageHolderTest extends TestCase
{
    /** How long the stage may take to come up, in seconds. */
    private const float READY_SECONDS = 180.0;

    /** How long it may take to come down, in seconds. */
    private const float STOPPED_SECONDS = 60.0;

    /** How often the test looks, in microseconds. */
    private const int LOOK_EVERY = 100_000;

    public function test_the_holder_brings_a_stage_up_and_leaves_nothing_once_the_run_ends(): void
    {
        $checkoutStorage = CheckoutStorage::look(dirname(base_path()));
        $run = StageRunFolder::open(dirname(base_path()).'/'.BrowserStage::FOLDER.'/'.BrowserStage::RUNS);
        $output = $run->path.'/'.BrowserStage::HOLDER_OUTPUT;
        $holder = proc_open([PHP_BINARY, '-d', 'xdebug.mode=off', 'artisan', 'mh:test:stage', $run->path], [
            0 => ['file', '/dev/null', 'r'], 1 => ['file', $output, 'a'], 2 => ['file', $output, 'a'],
        ], $pipes, base_path());
        $this->assertNotFalse($holder);

        try {
            $ready = $this->await($run, StageState::Ready, self::READY_SECONDS, $output);
            $this->assertNotNull($ready->serverUrl);
            $this->assertNotNull($ready->frontendUrl);
            $this->assertSame(200, $this->statusOf($ready->serverUrl, '/api/v1/health'));
            $this->assertSame(200, $this->statusOf($ready->frontendUrl, '/'));
            $world = preg_match('/The stage\'s run is (mh_testrun_[0-9a-f]{12})\./', (string) file_get_contents($output), $named) === 1 ? $named[1] : '';
            $this->assertNotSame('', $world, 'the holder names its run');
            $temporaryDirectory = sys_get_temp_dir().'/'.$world;
            $this->assertDirectoryExists($temporaryDirectory);
            $this->assertGreaterThanOrEqual(3, count($this->processesIn($temporaryDirectory)), 'the server, the frontend and the worker run in the stage\'s world');
            $this->assertNotSame([], glob($temporaryDirectory.'/frontendStorage/framework/sessions/*') ?: [], 'the frontend keeps its sessions in the stage\'s storage');

            $run->endRun();

            $stopped = $this->await($run, StageState::Stopped, self::STOPPED_SECONDS, $output);
            $this->assertNull($stopped->reason, (string) file_get_contents($output));
            $this->assertSame(0, proc_close($holder));
            $holder = null;
            $this->assertSame([], DB::select('select datname from pg_database where datname = ?', [$world]));
            $this->assertDirectoryDoesNotExist($temporaryDirectory);
            $this->assertSame([], $this->processesIn($temporaryDirectory));
            $this->assertSame([], CheckoutStorage::look(dirname(base_path()))->changesSince($checkoutStorage), 'the stage wrote nothing in the checkout\'s storage');
        } finally {
            if (is_resource($holder)) {
                proc_terminate($holder);
                proc_close($holder);
            }
            $run->remove();
        }
    }

    /**
     * Wait for the holder to say it has reached a state.
     *
     * @param  StageRunFolder  $run  The run.
     * @param  StageState  $state  The state.
     * @param  float  $seconds  How long to wait at most.
     * @param  string  $output  What the holder writes, shown when it does not get there.
     */
    private function await(StageRunFolder $run, StageState $state, float $seconds, string $output): StageStatus
    {
        $deadline = microtime(true) + $seconds;
        do {
            $status = StageStatus::read($run->path);
            if ($status !== null && ($status->state === $state || in_array($status->state, [StageState::Failed, StageState::Stopped], true))) {
                $this->assertSame($state, $status->state, ($status->reason ?? '')."\n".file_get_contents($output));

                return $status;
            }
            usleep(self::LOOK_EVERY);
        } while (microtime(true) < $deadline);
        $this->fail("The holder did not say {$state->value} within {$seconds} seconds:\n".file_get_contents($output));
    }

    /**
     * The status a stage's server answers a GET with, asked on the loopback with its own name as Host.
     *
     * @param  string  $address  The server's address for the browser.
     * @param  string  $path  The address asked.
     */
    private function statusOf(string $address, string $path): int
    {
        $host = (string) parse_url($address, PHP_URL_HOST);
        $port = (int) parse_url($address, PHP_URL_PORT);
        $context = stream_context_create(['http' => ['header' => "Host: {$host}:{$port}", 'ignore_errors' => true, 'timeout' => 10.0]]);
        @file_get_contents("http://127.0.0.1:{$port}{$path}", false, $context);
        $headers = http_get_last_response_headers() ?? [];

        return preg_match('#^HTTP/\S+\s+(\d{3})#', $headers[0] ?? '', $statusLine) === 1 ? (int) $statusLine[1] : 0;
    }

    /**
     * The processes still running with a stage's temp directory as theirs: the holder's programs all are.
     *
     * @param  string  $temporaryDirectory  The stage's temp directory.
     * @return list<int> Their process ids.
     */
    private function processesIn(string $temporaryDirectory): array
    {
        $found = [];
        foreach (glob('/proc/[0-9]*') ?: [] as $process) {
            $environment = @file_get_contents($process.'/environ');
            $state = @file_get_contents($process.'/stat');
            $zombie = is_string($state) && preg_match('/^\d+ \(.*\) Z /s', $state) === 1;
            if (is_string($environment) && ! $zombie && in_array('TMPDIR='.$temporaryDirectory, explode("\0", $environment), true)) {
                $found[] = (int) basename($process);
            }
        }

        return $found;
    }
}
