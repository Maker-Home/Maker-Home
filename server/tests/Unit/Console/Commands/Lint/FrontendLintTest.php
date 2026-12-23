<?php

declare(strict_types=1);

namespace Tests\Unit\Console\Commands\Lint;

use App\Console\Commands\Lint\FrontendCheckout;
use Illuminate\Process\FakeProcessResult;
use Illuminate\Process\PendingProcess;
use Illuminate\Support\Facades\Process;
use Tests\TestCase;

/**
 * The frontend's half of `mh lint`: pint and larastan over the frontend's folder with a storage of their own.
 */
final class FrontendLintTest extends TestCase
{
    private string $frontend;

    public function test_pint_checks_the_frontend_and_its_artisan_in_its_folder_after_the_server(): void
    {
        Process::fake();

        [$exitCode] = $this->runCommand('mh:lint:pint');

        $this->assertSame(0, $exitCode);
        Process::assertRanTimes(fn (PendingProcess $process): bool => $process->command === [PHP_BINARY, 'vendor/bin/pint', '--test', '--parallel', '--max-processes', '4'] && $process->path === $this->frontend, 1);
        Process::assertRanTimes(fn (PendingProcess $process): bool => $process->command === [PHP_BINARY, 'vendor/bin/pint', '--test', '--parallel', '--max-processes', '4', 'artisan'] && $process->path === $this->frontend, 1);
        Process::assertRanTimes(fn (PendingProcess $process): bool => $process->path === base_path(), 2);
        Process::assertDidntRun(fn (PendingProcess $process): bool => isset($process->environment['LARAVEL_STORAGE_PATH']));
    }

    public function test_a_killed_runs_storage_is_removed_by_the_next_larastan_and_a_running_ones_is_kept(): void
    {
        $abandoned = sys_get_temp_dir().'/mhLintFrontendabandoned';
        $running = sys_get_temp_dir().'/mhLintFrontendrunning';
        mkdir($abandoned.'/framework/views', 0700, true);
        touch($abandoned.'/framework/views/page.php', time() - 90000);
        touch($abandoned, time() - 90000);
        mkdir($running, 0700);
        Process::fake();

        $this->runCommand('mh:lint:larastan');

        $this->assertDirectoryDoesNotExist($abandoned);
        $this->assertDirectoryExists($running);
        rmdir($running);
    }

    public function test_larastan_checks_the_frontend_with_a_storage_of_its_own_that_is_removed_afterwards(): void
    {
        Process::fake();

        [$exitCode] = $this->runCommand('mh:lint:larastan');

        $this->assertSame(0, $exitCode);
        $storage = null;
        Process::assertRan(function (PendingProcess $process) use (&$storage): bool {
            if ($process->path !== $this->frontend || $process->command !== [PHP_BINARY, 'vendor/bin/phpstan', 'analyse', '--no-progress', '--memory-limit=2G']) {
                return false;
            }
            $storage = $process->environment['LARAVEL_STORAGE_PATH'] ?? null;

            return is_string($storage) && str_starts_with($storage, sys_get_temp_dir().'/')
                && $process->environment['APP_PACKAGES_CACHE'] === $storage.'/bootstrapCache/packages.php';
        });
        $this->assertIsString($storage);
        $this->assertDirectoryDoesNotExist($storage);
    }

    public function test_a_finding_in_the_frontend_fails_the_check(): void
    {
        Process::fake(fn (PendingProcess $process): FakeProcessResult => Process::result(exitCode: $process->path === $this->frontend ? 4 : 0));

        [$pint] = $this->runCommand('mh:lint:pint');
        [$larastan] = $this->runCommand('mh:lint:larastan');

        $this->assertSame(4, $pint);
        $this->assertSame(4, $larastan);
    }

    public function test_a_frontend_without_its_packages_fails_and_says_how_to_install_them(): void
    {
        unlink($this->frontend.'/vendor/bin/pint');
        Process::fake();

        [$exitCode, $printed] = $this->runCommand('mh:lint:pint');

        $this->assertSame(1, $exitCode);
        $this->assertStringContainsString('The frontend has no vendor/bin/pint', $printed);
        Process::assertDidntRun(fn (PendingProcess $process): bool => $process->path === $this->frontend);
    }

    public function test_with_no_frontend_app_its_code_is_not_checked_and_the_check_of_its_dependencies_fails(): void
    {
        unlink($this->frontend.'/composer.json');
        Process::fake([
            '*composer*audit*' => Process::result(output: '{"advisories":[],"abandoned":[]}'),
            '*npm*audit*' => Process::result(output: '{"auditReportVersion":2,"vulnerabilities":{},"metadata":{"dependencies":{"total":12}}}'),
            '*' => Process::result(),
        ]);

        [$exitCode, $printed] = $this->runCommand('mh:lint');

        $this->assertSame(1, $exitCode, $printed);
        $this->assertStringContainsString('mh lint: dependencies found problems.', $printed);
        $this->assertStringContainsString('The frontend: the dependencies could not be checked: there is no composer.json', $printed);
        Process::assertDidntRun(fn (PendingProcess $process): bool => $process->path === $this->frontend);
    }

    public function test_the_frontends_folder_is_the_one_beside_the_servers(): void
    {
        $this->assertSame(base_path('../referenceFrontend'), (new FrontendCheckout($this->app))->path);
    }

    /**
     * A frontend folder in the run's temp directory, with a composer.json and both tools.
     */
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->frontend = sys_get_temp_dir().'/frontend'.bin2hex(random_bytes(4));
        mkdir($this->frontend.'/vendor/bin', 0700, true);
        foreach (['composer.json', 'vendor/bin/pint', 'vendor/bin/phpstan'] as $file) {
            touch($this->frontend.'/'.$file);
        }
        $this->swap(FrontendCheckout::class, new FrontendCheckout($this->app, $this->frontend));
    }
}
