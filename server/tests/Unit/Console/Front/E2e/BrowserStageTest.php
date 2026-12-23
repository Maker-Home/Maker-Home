<?php

declare(strict_types=1);

namespace Tests\Unit\Console\Front\E2e;

use App\Console\Front\E2e\BrowserStage;
use App\Console\Front\E2e\StageRunFolder;
use App\Console\Front\E2e\StageState;
use App\Console\Front\E2e\StageStatus;
use App\Console\Front\Workplace;
use PHPUnit\Framework\TestCase;
use Tests\Support\E2e\StagingProcessRunner;
use Tests\Support\FixedHostDetails;
use Tests\Support\MemoryTerminal;

/**
 * A browser test run: the stage's holder in the server's container, Playwright in a container of its own, the
 * report kept and the run's folder gone, and each way a run fails said.
 */
final class BrowserStageTest extends TestCase
{
    private const string FRONTEND = 'http://frontend.localhost:41001';

    private const string SERVER = 'http://server.localhost:41002';

    private string $checkout;

    private string $user;

    /** @var list<StagingProcessRunner> */
    private array $runners = [];

    public function test_a_run_starts_the_holder_in_the_server_container_then_runs_playwright_in_a_container_of_its_own(): void
    {
        $processes = new StagingProcessRunner($this->checkout, $this->ready());
        $terminal = new MemoryTerminal;

        $this->assertSame(0, $this->stage($processes, $terminal)->run('portal', ['--grep', 'badge']));
        $this->assertSame([
            "docker compose exec -d -T --user {$this->user} -e HOME=/tmp -e MH_IN_CONTAINER=1 -w /opt/makerhome/server mh-server sh -c "
                .'php artisan mh:test:stage "$1" >"$1/holder.out" 2>&1; echo $? >"$1/.holder.exit"; mv "$1/.holder.exit" "$1/holder.exit" holder /opt/makerhome/tests/e2e/runs/NAME',
            "docker compose exec -T --user {$this->user} -w /opt/makerhome/referenceFrontend mh-server sh -c ".$this->routesShell().' routes /opt/makerhome/tests/e2e/runs/NAME',
            "docker compose run --rm --no-deps -T --name makerhome-e2e-NAME --user {$this->user} -e HOME=/tmp -e NPM_CONFIG_UPDATE_NOTIFIER=false -e MH_E2E_RUN_FOLDER=/opt/makerhome/tests/e2e/runs/NAME"
                .' -e MH_E2E_FRONTEND_URL='.self::FRONTEND.' -e MH_E2E_SERVER_URL='.self::SERVER.' mh-playwright npx playwright test --project portal --grep badge',
        ], $processes->commandLines());
        $this->assertStringContainsString('The stage is up: the frontend at '.self::FRONTEND.', the server at '.self::SERVER.'.', $terminal->output());
    }

    public function test_the_public_and_phone_words_each_run_their_own_project_and_no_word_runs_every_project(): void
    {
        $processes = new StagingProcessRunner($this->checkout, $this->ready());

        $this->stage($processes)->run('public', []);
        $this->stage($processes)->run('phone', []);
        $this->stage($processes)->run(null, []);

        $lines = $processes->commandLines();
        $this->assertStringEndsWith('mh-playwright npx playwright test --project public', $lines[2]);
        $this->assertStringEndsWith('mh-playwright npx playwright test --project phone', $lines[5]);
        $this->assertStringEndsWith('mh-playwright npx playwright test', $lines[8]);
    }

    public function test_after_the_run_the_report_is_kept_and_the_run_folder_is_gone(): void
    {
        $processes = new StagingProcessRunner($this->checkout, $this->ready());
        $terminal = new MemoryTerminal;

        $this->stage($processes, $terminal)->run('admin', []);

        $this->assertFileExists($this->checkout.'/tests/e2e/report/index.html');
        $this->assertSame([], glob($this->checkout.'/tests/e2e/runs/*') ?: []);
        $this->assertStringContainsString('The report: tests/e2e/report/index.html', $terminal->output());
        $this->assertSame('', $terminal->errors());
    }

    public function test_a_run_started_while_another_is_being_taken_down_leaves_that_runs_folder_and_report_alone(): void
    {
        $processes = new StagingProcessRunner($this->checkout, $this->ready(), holderOpensAnotherRun: true);
        $terminal = new MemoryTerminal;

        $this->assertSame(0, $this->stage($processes, $terminal, stopSeconds: 10.0)->run('admin', []));

        $this->assertFileExists($this->checkout.'/tests/e2e/report/index.html');
        $this->assertStringContainsString('The report: tests/e2e/report/index.html', $terminal->output());
        $this->assertSame('', $terminal->errors());
        $another = (string) file_get_contents($this->checkout.'/tests/e2e/anotherRun');
        $this->assertDirectoryExists($this->checkout.'/tests/e2e/runs/'.$another);
    }

    public function test_a_run_removes_the_last_runs_logs_before_the_stage_is_built(): void
    {
        file_put_contents($this->checkout.'/tests/e2e/'.BrowserStage::SERVER_LOG, "an earlier run's line\n");
        file_put_contents($this->checkout.'/tests/e2e/'.BrowserStage::FRONTEND_LOG, "an earlier run's line\n");
        $processes = new StagingProcessRunner($this->checkout, $this->ready());
        $foundDuring = null;
        $processes->onPlaywright(function () use (&$foundDuring): void {
            $foundDuring = glob($this->checkout.'/tests/e2e/*Log') ?: [];
        });

        $this->assertSame(0, $this->stage($processes)->run('admin', []));

        $this->assertSame([], $foundDuring);
        $this->assertFileDoesNotExist($this->checkout.'/tests/e2e/'.BrowserStage::SERVER_LOG);
        $this->assertFileDoesNotExist($this->checkout.'/tests/e2e/'.BrowserStage::FRONTEND_LOG);
    }

    public function test_a_run_that_writes_into_the_checkouts_storage_fails_and_names_what_it_wrote(): void
    {
        $processes = new StagingProcessRunner($this->checkout, $this->ready());
        $processes->onPlaywright(function (): void {
            touch($this->checkout.'/referenceFrontend/storage/framework/sessions/aSession');
            mkdir($this->checkout.'/server/storage/framework/cache/sessionLocks', 0700, true);
            file_put_contents($this->checkout.'/server/storage/framework/.gitignore', "*\n!.gitignore\nmore\n");
        });
        $terminal = new MemoryTerminal;

        $this->assertSame(1, $this->stage($processes, $terminal)->run('admin', []));

        $this->assertStringContainsString("The browser stage wrote into the checkout's storage, which a stage never does:", $terminal->errors());
        $this->assertStringContainsString('referenceFrontend/storage/framework/sessions/aSession (new)', $terminal->errors());
        $this->assertStringContainsString('server/storage/framework/cache/sessionLocks (new)', $terminal->errors());
        $this->assertStringContainsString('server/storage/framework/.gitignore (changed)', $terminal->errors());
        $this->assertSame([], glob($this->checkout.'/tests/e2e/runs/*') ?: []);
    }

    public function test_a_failing_run_that_also_writes_into_the_checkouts_storage_keeps_playwrights_exit_code(): void
    {
        $processes = new StagingProcessRunner($this->checkout, $this->ready(), playwrightExit: 3);
        $processes->onPlaywright(function (): void {
            unlink($this->checkout.'/referenceFrontend/storage/framework/sessions/.gitignore');
        });
        $terminal = new MemoryTerminal;

        $this->assertSame(3, $this->stage($processes, $terminal)->run('admin', []));
        $this->assertStringContainsString('referenceFrontend/storage/framework/sessions/.gitignore (gone)', $terminal->errors());
    }

    public function test_a_stage_that_stopped_by_itself_during_the_run_says_why(): void
    {
        $processes = new StagingProcessRunner($this->checkout, $this->ready(), playwrightExit: 1, stopReason: "the worker stopped:\nno such table");
        $terminal = new MemoryTerminal;

        $this->assertSame(1, $this->stage($processes, $terminal)->run('admin', []));
        $this->assertStringContainsString("The stage stopped by itself: the worker stopped:\nno such table", $terminal->errors());
    }

    public function test_a_stage_that_stops_because_the_run_ended_says_nothing_more(): void
    {
        $terminal = new MemoryTerminal;

        $this->stage(new StagingProcessRunner($this->checkout, $this->ready()), $terminal)->run('admin', []);

        $this->assertStringNotContainsString('stopped by itself', $terminal->errors());
    }

    public function test_a_holder_that_ends_before_it_says_anything_is_not_waited_for_and_its_words_are_shown(): void
    {
        $processes = new StagingProcessRunner($this->checkout, null, holderEndsSaying: "PHP Parse error: syntax error in routes/api/people.php on line 4\n");
        $terminal = new MemoryTerminal;
        $started = microtime(true);

        $this->assertSame(1, $this->stage($processes, $terminal, startSeconds: 30.0)->run('admin', []));
        $this->assertLessThan(10.0, microtime(true) - $started);
        $this->assertStringContainsString('The stage\'s holder ended (exit 1) without saying the stage was up or had stopped; it wrote:', $terminal->errors());
        $this->assertStringContainsString('PHP Parse error: syntax error in routes/api/people.php on line 4', $terminal->errors());
        $this->assertCount(1, $processes->commandLines());
        $this->assertSame([], glob($this->checkout.'/tests/e2e/runs/*') ?: []);
    }

    public function test_an_interrupt_removes_the_playwright_container_and_takes_the_stage_down(): void
    {
        $processes = new StagingProcessRunner($this->checkout, playwrightContainerFound: true);
        $terminal = new MemoryTerminal;
        $run = StageRunFolder::open($this->checkout.'/tests/e2e/runs');

        $exit = $this->stage($processes, $terminal)->interrupt($run, SIGTERM);

        $this->assertSame(128 + SIGTERM, $exit);
        $this->assertSame([
            'docker ps --all --quiet --filter name=^makerhome-e2e-NAME$',
            'docker rm --force makerhome-e2e-NAME',
        ], $processes->commandLines());
        $this->assertStringContainsString('Interrupted: taking the browser stage down.', $terminal->errors());
        $this->assertDirectoryDoesNotExist($run->path);
        $this->assertTrue(StageRunFolder::frontIsGone($run->path));
        $this->assertTrue(StageRunFolder::runHasEnded($run->path));
    }

    public function test_an_interrupt_with_no_playwright_container_removes_nothing_in_docker(): void
    {
        $processes = new StagingProcessRunner($this->checkout);
        $run = StageRunFolder::open($this->checkout.'/tests/e2e/runs');

        $this->stage($processes)->interrupt($run, SIGINT);

        $this->assertCount(1, $processes->commandLines());
        $this->assertDirectoryDoesNotExist($run->path);
    }

    public function test_a_failing_playwright_run_passes_its_exit_code_back_and_the_stage_still_comes_down(): void
    {
        $processes = new StagingProcessRunner($this->checkout, $this->ready(), playwrightExit: 1);
        $terminal = new MemoryTerminal;

        $this->assertSame(1, $this->stage($processes, $terminal)->run('admin', []));
        $this->assertStringContainsString('The browser tests failed (Playwright exited 1).', $terminal->errors());
        $this->assertFileExists($this->checkout.'/tests/e2e/report/index.html');
        $this->assertSame([], glob($this->checkout.'/tests/e2e/runs/*') ?: []);
    }

    public function test_a_stage_that_cannot_be_built_says_why_and_playwright_is_not_run(): void
    {
        $processes = new StagingProcessRunner($this->checkout, new StageStatus(StageState::Failed, reason: 'mh db install failed'));
        $terminal = new MemoryTerminal;

        $this->assertSame(1, $this->stage($processes, $terminal, stopSeconds: 0.0)->run('admin', []));
        $this->assertCount(1, $processes->commandLines());
        $this->assertStringContainsString('The stage could not be built: mh db install failed.', $terminal->errors());
        $this->assertSame([], glob($this->checkout.'/tests/e2e/runs/*') ?: []);
    }

    public function test_a_holder_the_container_cannot_start_is_not_waited_for(): void
    {
        $processes = new StagingProcessRunner($this->checkout, null, holderExit: 1);
        $terminal = new MemoryTerminal;

        $this->assertSame(1, $this->stage($processes, $terminal)->run('admin', []));
        $this->assertStringContainsString('could not start the stage (exit 1)', $terminal->errors());
        $this->assertSame([], glob($this->checkout.'/tests/e2e/runs/*') ?: []);
    }

    public function test_a_stage_that_never_says_it_is_up_fails_at_its_deadline(): void
    {
        $processes = new StagingProcessRunner($this->checkout, new StageStatus(StageState::Starting));
        $terminal = new MemoryTerminal;

        $this->assertSame(1, $this->stage($processes, $terminal, startSeconds: 0.5)->run('admin', []));
        $this->assertStringContainsString('The stage did not come up within 0.5 seconds.', $terminal->errors());
        $this->assertSame([], glob($this->checkout.'/tests/e2e/runs/*') ?: []);
    }

    public function test_a_holder_that_ends_without_saying_it_stopped_is_not_waited_for(): void
    {
        $processes = new StagingProcessRunner($this->checkout, $this->ready(), holderStops: false);
        $terminal = new MemoryTerminal;
        $started = microtime(true);

        $this->stage($processes, $terminal, stopSeconds: 30.0)->run('admin', []);

        $this->assertLessThan(10.0, microtime(true) - $started);
        $this->assertStringContainsString('The stage\'s holder ended (exit 0) without saying the stage was up or had stopped', $terminal->errors());
    }

    public function test_an_unknown_project_runs_nothing(): void
    {
        $processes = new StagingProcessRunner($this->checkout, $this->ready());
        $terminal = new MemoryTerminal;

        $this->assertSame(1, $this->stage($processes, $terminal)->run('kiosk', []));
        $this->assertSame([], $processes->commandLines());
        $this->assertStringContainsString("there is no browser project 'kiosk'. The projects are public, phone, portal, admin, tablet, stage, signIn.", $terminal->errors());
    }

    public function test_packages_older_than_the_lock_file_are_installed_first_in_the_playwright_container(): void
    {
        touch($this->checkout.'/tests/e2e/node_modules/.package-lock.json', time() - 60);
        $processes = new StagingProcessRunner($this->checkout, $this->ready());

        $this->stage($processes)->run('admin', []);

        $this->assertSame("docker compose run --rm --no-deps -T --user {$this->user} -e HOME=/tmp -e NPM_CONFIG_UPDATE_NOTIFIER=false mh-playwright npm ci --no-audit --no-fund", $processes->commandLines()[0]);
        $this->assertCount(4, $processes->commandLines());
    }

    public function test_packages_older_than_the_lock_file_are_not_installed_while_another_run_is_going(): void
    {
        touch($this->checkout.'/tests/e2e/node_modules/.package-lock.json', time() - 60);
        $going = StageRunFolder::open($this->checkout.'/tests/e2e/runs');
        $using = new \SplFileObject($this->checkout.'/tests/e2e/node_modules.lock', 'c');
        $this->assertTrue($using->flock(LOCK_SH));
        $processes = new StagingProcessRunner($this->checkout, $this->ready());
        $terminal = new MemoryTerminal;

        $this->assertSame(1, $this->stage($processes, $terminal)->run('admin', []));

        $this->assertSame([], $processes->commandLines());
        $this->assertStringContainsString('another run is using the ones installed', $terminal->errors());
        $this->assertDirectoryExists($going->path);
        $using->flock(LOCK_UN);
        $going->remove();
    }

    public function test_a_run_holds_the_packages_shared_so_an_install_cannot_start_under_it(): void
    {
        $processes = new StagingProcessRunner($this->checkout, $this->ready());
        $lockFile = $this->checkout.'/tests/e2e/node_modules.lock';
        $heldDuring = null;
        $stage = $this->stage($processes);
        $processes->onPlaywright(static function () use ($lockFile, &$heldDuring): void {
            $installer = new \SplFileObject($lockFile, 'c');
            $heldDuring = ! $installer->flock(LOCK_EX | LOCK_NB);
        });

        $stage->run('admin', []);

        $this->assertTrue($heldDuring);
        $installer = new \SplFileObject($lockFile, 'c');
        $this->assertTrue($installer->flock(LOCK_EX | LOCK_NB), 'the run lets the packages go when it ends');
    }

    public function test_packages_that_cannot_be_installed_stop_the_run_before_the_stage(): void
    {
        unlink($this->checkout.'/tests/e2e/node_modules/.package-lock.json');
        $processes = new StagingProcessRunner($this->checkout, $this->ready(), npmExit: 1);
        $terminal = new MemoryTerminal;

        $this->assertSame(1, $this->stage($processes, $terminal)->run('admin', []));
        $this->assertCount(1, $processes->commandLines());
        $this->assertStringContainsString('npm ci failed in the Playwright container (exit 1)', $terminal->errors());
    }

    public function test_a_run_removes_the_folder_of_a_run_whose_front_is_gone_and_leaves_a_live_ones(): void
    {
        $runs = $this->checkout.'/tests/e2e/runs';
        mkdir($runs.'/aaaaaaaaaaaa', 0700, true);
        touch($runs.'/aaaaaaaaaaaa/front.lock');
        mkdir($runs.'/bbbbbbbbbbbb', 0700, true);
        $held = new \SplFileObject($runs.'/bbbbbbbbbbbb/front.lock', 'c');
        $this->assertTrue($held->flock(LOCK_EX | LOCK_NB));

        $this->stage(new StagingProcessRunner($this->checkout, $this->ready()))->run('admin', []);

        $this->assertDirectoryDoesNotExist($runs.'/aaaaaaaaaaaa');
        $this->assertDirectoryExists($runs.'/bbbbbbbbbbbb');
        $held->flock(LOCK_UN);
    }

    public function test_a_checkout_without_the_configuration_has_no_browser_tests(): void
    {
        unlink($this->checkout.'/tests/e2e/playwright.config.js');
        $terminal = new MemoryTerminal;

        $this->assertSame(1, $this->stage(new StagingProcessRunner($this->checkout), $terminal)->run(null, []));
        $this->assertStringContainsString('tests/e2e/playwright.config.js is missing', $terminal->errors());
    }

    #[\Override]
    protected function tearDown(): void
    {
        foreach ($this->runners as $runner) {
            $runner->awaitHolders();
        }
    }

    #[\Override]
    protected function setUp(): void
    {
        $this->checkout = sys_get_temp_dir().'/checkout'.bin2hex(random_bytes(4));
        mkdir($this->checkout.'/tests/e2e/node_modules', 0700, true);
        touch($this->checkout.'/tests/e2e/playwright.config.js');
        touch($this->checkout.'/tests/e2e/package-lock.json', time() - 30);
        touch($this->checkout.'/tests/e2e/node_modules/.package-lock.json');
        foreach (['server/storage/framework/sessions', 'referenceFrontend/storage/framework/sessions'] as $storage) {
            mkdir($this->checkout.'/'.$storage, 0700, true);
            file_put_contents($this->checkout.'/'.$storage.'/.gitignore', "*\n!.gitignore\n");
            file_put_contents($this->checkout.'/'.dirname($storage).'/.gitignore', "*\n!.gitignore\n");
        }
        $this->user = fileowner($this->checkout).':'.filegroup($this->checkout);
    }

    /**
     * The shell line that lists the frontend's GET routes into the run's folder.
     */
    private function routesShell(): string
    {
        return 'S="$1/routesStorage"; mkdir -p "$S/framework/cache/data" "$S/framework/views" "$S/bootstrapCache" "$S/logs" '
            .'&& env -i PATH=/usr/local/bin:/usr/bin:/bin HOME=/tmp TMPDIR="$S" MH_ENVIRONMENT=testing LARAVEL_STORAGE_PATH="$S" '
            .'APP_SERVICES_CACHE="$S/bootstrapCache/services.php" APP_PACKAGES_CACHE="$S/bootstrapCache/packages.php" '
            .'APP_CONFIG_CACHE="$S/bootstrapCache/config.php" APP_ROUTES_CACHE="$S/bootstrapCache/routes.php" '
            .'APP_EVENTS_CACHE="$S/bootstrapCache/events.php" MH_LOG_WRITE=file MH_LOG_FILE="$S/log" '
            .'php artisan route:list --json --method=GET >"$1/.routes.json" && mv "$1/.routes.json" "$1/routes.json"';
    }

    /**
     * The stage the holder reports once it is up.
     */
    private function ready(): StageStatus
    {
        return new StageStatus(StageState::Ready, self::SERVER, self::FRONTEND);
    }

    /**
     * The browser stage over the test's checkout.
     *
     * @param  StagingProcessRunner  $processes  The pretend runner.
     * @param  ?MemoryTerminal  $terminal  Where it writes.
     * @param  float  $startSeconds  How long it waits for the stage to come up.
     * @param  float  $stopSeconds  How long it waits for the stage to come down.
     */
    private function stage(StagingProcessRunner $processes, ?MemoryTerminal $terminal = null, float $startSeconds = 1.0, float $stopSeconds = 1.0): BrowserStage
    {
        $workplace = new Workplace(new FixedHostDetails, $processes, $this->checkout);
        $this->runners[] = $processes;

        return new BrowserStage($workplace, $processes, ($terminal ?? new MemoryTerminal)->terminal, $startSeconds, $stopSeconds, $processes);
    }
}
