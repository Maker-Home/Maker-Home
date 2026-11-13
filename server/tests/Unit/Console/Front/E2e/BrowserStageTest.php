<?php

declare(strict_types=1);

namespace Tests\Unit\Console\Front\E2e;

use App\Console\Front\E2e\BrowserStage;
use App\Console\Front\E2e\StageState;
use App\Console\Front\E2e\StageStatus;
use App\Console\Front\Workplace;
use PHPUnit\Framework\TestCase;
use Tests\Support\E2e\StagingProcessRunner;
use Tests\Support\FixedHostFacts;
use Tests\Support\MemoryTerminal;

final class BrowserStageTest extends TestCase
{
    private const string FRONTEND = 'http://frontend.localhost:41001';

    private const string SERVER = 'http://server.localhost:41002';

    private string $checkout;

    private string $user;

    public function test_a_run_starts_the_holder_in_the_server_container_then_runs_playwright_in_a_container_of_its_own(): void
    {
        $processes = new StagingProcessRunner($this->checkout, $this->ready());
        $terminal = new MemoryTerminal;

        $this->assertSame(0, $this->stage($processes, $terminal)->run('portal', ['--grep', 'badge']));
        $this->assertSame([
            "docker compose exec -d -T --user {$this->user} -e HOME=/tmp -e MH_IN_CONTAINER=1 -w /srv/makerhome/server mh-server php artisan mh:test:stage /srv/makerhome/tests/e2e/runs/NAME",
            "docker compose run --rm --no-deps -T --name makerhome-e2e-NAME --user {$this->user} -e HOME=/tmp -e NPM_CONFIG_UPDATE_NOTIFIER=false -e MH_E2E_RUN_FOLDER=/srv/makerhome/tests/e2e/runs/NAME"
                .' -e MH_E2E_FRONTEND_URL='.self::FRONTEND.' -e MH_E2E_SERVER_URL='.self::SERVER.' mh-playwright npx playwright test --project portal --grep badge',
        ], $processes->commandLines());
        $this->assertStringContainsString('The stage is up: the frontend at '.self::FRONTEND.', the server at '.self::SERVER.'.', $terminal->output());
    }

    public function test_the_public_word_runs_the_desktop_and_the_phone_projects_and_no_word_runs_every_project(): void
    {
        $processes = new StagingProcessRunner($this->checkout, $this->ready());

        $this->stage($processes)->run('public', []);
        $this->stage($processes)->run(null, []);

        $lines = $processes->commandLines();
        $this->assertStringEndsWith('mh-playwright npx playwright test --project public --project publicPhone', $lines[1]);
        $this->assertStringEndsWith('mh-playwright npx playwright test', $lines[3]);
    }

    public function test_after_the_run_the_report_is_kept_and_the_runs_folder_is_gone(): void
    {
        $processes = new StagingProcessRunner($this->checkout, $this->ready());
        $terminal = new MemoryTerminal;

        $this->stage($processes, $terminal)->run('admin', []);

        $this->assertFileExists($this->checkout.'/tests/e2e/report/index.html');
        $this->assertDirectoryDoesNotExist($this->checkout.'/tests/e2e/runs');
        $this->assertStringContainsString('The report: tests/e2e/report/index.html', $terminal->output());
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

        $this->assertSame(1, $this->stage($processes, $terminal, startSeconds: 0.0, stopSeconds: 0.0)->run('admin', []));
        $this->assertStringContainsString('The stage did not come up within 0 seconds.', $terminal->errors());
        $this->assertStringContainsString('The stage did not say it had stopped within 0 seconds', $terminal->errors());
    }

    public function test_an_unknown_project_runs_nothing(): void
    {
        $processes = new StagingProcessRunner($this->checkout, $this->ready());
        $terminal = new MemoryTerminal;

        $this->assertSame(1, $this->stage($processes, $terminal)->run('kiosk', []));
        $this->assertSame([], $processes->commandLines());
        $this->assertStringContainsString("there is no browser project 'kiosk'. The projects are public, portal, admin, tablet, stage.", $terminal->errors());
    }

    public function test_packages_older_than_the_lock_file_are_installed_first_in_the_playwright_container(): void
    {
        touch($this->checkout.'/tests/e2e/node_modules/.package-lock.json', time() - 60);
        $processes = new StagingProcessRunner($this->checkout, $this->ready());

        $this->stage($processes)->run('admin', []);

        $this->assertSame("docker compose run --rm --no-deps -T --user {$this->user} -e HOME=/tmp -e NPM_CONFIG_UPDATE_NOTIFIER=false mh-playwright npm ci --no-audit --no-fund", $processes->commandLines()[0]);
        $this->assertCount(3, $processes->commandLines());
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
    protected function setUp(): void
    {
        $this->checkout = sys_get_temp_dir().'/checkout'.bin2hex(random_bytes(4));
        mkdir($this->checkout.'/tests/e2e/node_modules', 0700, true);
        touch($this->checkout.'/tests/e2e/playwright.config.js');
        touch($this->checkout.'/tests/e2e/package-lock.json', time() - 30);
        touch($this->checkout.'/tests/e2e/node_modules/.package-lock.json');
        $this->user = fileowner($this->checkout).':'.filegroup($this->checkout);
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
        $workplace = new Workplace(new FixedHostFacts, $processes, $this->checkout);

        return new BrowserStage($workplace, $processes, ($terminal ?? new MemoryTerminal)->terminal, $startSeconds, $stopSeconds);
    }
}
