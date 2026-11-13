<?php

declare(strict_types=1);

namespace Tests\Unit\Console\Front;

use App\Console\Front\BrowserTestRunner;
use App\Console\Front\TestCommand;
use App\Console\Front\Workplace;
use PHPUnit\Framework\TestCase;
use Tests\Support\FixedHostFacts;
use Tests\Support\MemoryTerminal;
use Tests\Support\RecordingProcessRunner;

final class TestCommandTest extends TestCase
{
    private string $checkout;

    public function test_unit_and_integration_name_the_unit_and_feature_suites_without_coverage(): void
    {
        $processes = new RecordingProcessRunner;
        $test = $this->command($processes, new FixedHostFacts(['pdo_pgsql', 'xdebug']));

        $this->assertSame(0, $test->run(['phpunit', 'unit']));
        $this->assertSame(0, $test->run(['phpunit', 'integration', '--filter', 'KeyringTest']));
        $this->assertSame([
            'php vendor/bin/phpunit --testsuite Unit',
            'php vendor/bin/phpunit --testsuite Feature --filter KeyringTest',
        ], $processes->commandLines());
        $this->assertSame($this->checkout.'/server', $processes->runs()[0]['workingDirectory']);
    }

    public function test_the_whole_run_asks_for_coverage_when_a_driver_is_there(): void
    {
        $processes = new RecordingProcessRunner;
        $this->command($processes, new FixedHostFacts(['pdo_pgsql', 'xdebug']))->run(['phpunit']);

        $this->assertSame(['php vendor/bin/phpunit --coverage-html tests/coverage --coverage-text'], $processes->commandLines());
        $this->assertSame(['XDEBUG_MODE' => 'coverage'], $processes->runs()[0]['environment']);
    }

    public function test_without_a_driver_the_whole_run_says_so_and_runs_without_coverage(): void
    {
        $processes = new RecordingProcessRunner;
        $terminal = new MemoryTerminal;
        $this->command($processes, new FixedHostFacts(['pdo_pgsql']), $terminal)->run(['phpunit']);

        $this->assertSame(['php vendor/bin/phpunit'], $processes->commandLines());
        $this->assertStringContainsString('no coverage driver', $terminal->output());
    }

    public function test_a_failing_suite_stops_the_run_with_its_exit_code(): void
    {
        mkdir($this->checkout.'/referenceFrontend');
        touch($this->checkout.'/referenceFrontend/phpunit.xml');
        $processes = new RecordingProcessRunner([2]);

        $this->assertSame(2, $this->command($processes, new FixedHostFacts(['pdo_pgsql']))->run(['phpunit', 'unit']));
        $this->assertCount(1, $processes->runs());
    }

    public function test_the_frontends_suites_run_after_the_servers(): void
    {
        mkdir($this->checkout.'/referenceFrontend');
        touch($this->checkout.'/referenceFrontend/phpunit.xml');
        $processes = new RecordingProcessRunner;

        $this->command($processes, new FixedHostFacts(['pdo_pgsql']))->run(['phpunit', 'unit']);

        $this->assertSame($this->checkout.'/referenceFrontend', $processes->runs()[1]['workingDirectory']);
    }

    public function test_sandbox_runs_only_the_sandbox_group(): void
    {
        $processes = new RecordingProcessRunner;
        $this->command($processes, new FixedHostFacts(['pdo_pgsql']))->run(['sandbox']);

        $this->assertSame(['php vendor/bin/phpunit --group sandbox'], $processes->commandLines());
    }

    public function test_the_browser_tests_say_they_are_not_built_until_the_stage_exists(): void
    {
        $terminal = new MemoryTerminal;

        $this->assertSame(1, $this->command(new RecordingProcessRunner, new FixedHostFacts(['pdo_pgsql']), $terminal)->run(['e2e']));
        $this->assertStringContainsString('has no browser stage', $terminal->errors());
    }

    public function test_all_runs_phpunit_then_the_browser_tests(): void
    {
        $stage = new class implements BrowserTestRunner
        {
            /** @var list<array{0: ?string, 1: list<string>}> */
            public array $runs = [];

            /**
             * Record the run.
             *
             * @param  ?string  $project  The project.
             * @param  list<string>  $passThrough  Further arguments.
             */
            #[\Override]
            public function run(?string $project, array $passThrough): int
            {
                $this->runs[] = [$project, $passThrough];

                return 0;
            }
        };
        $processes = new RecordingProcessRunner;
        $test = new TestCommand(new Workplace(new FixedHostFacts(['pdo_pgsql']), $processes, $this->checkout), new FixedHostFacts(['pdo_pgsql']), (new MemoryTerminal)->terminal, $stage);

        $this->assertSame(0, $test->run(['all']));
        $this->assertSame(0, $test->run(['e2e', 'portal', '--headed']));
        $this->assertSame([[null, []], ['portal', ['--headed']]], $stage->runs);
        $this->assertSame(['php vendor/bin/phpunit'], $processes->commandLines());
    }

    public function test_a_word_that_is_not_a_test_command_is_an_error(): void
    {
        $this->assertSame(1, $this->command(new RecordingProcessRunner, new FixedHostFacts(['pdo_pgsql']))->run(['everything']));
    }

    /**
     * A checkout in the run's temp directory with the server's phpunit.xml.
     */
    #[\Override]
    protected function setUp(): void
    {
        $this->checkout = sys_get_temp_dir().'/checkout'.bin2hex(random_bytes(4));
        mkdir($this->checkout.'/server', 0700, true);
        touch($this->checkout.'/server/phpunit.xml');
    }

    /**
     * The command over a pretend host.
     *
     * @param  RecordingProcessRunner  $processes  The pretend runner.
     * @param  FixedHostFacts  $host  The pretend host.
     * @param  ?MemoryTerminal  $terminal  Where it writes.
     */
    private function command(RecordingProcessRunner $processes, FixedHostFacts $host, ?MemoryTerminal $terminal = null): TestCommand
    {
        return new TestCommand(new Workplace($host, $processes, $this->checkout), $host, ($terminal ?? new MemoryTerminal)->terminal, null);
    }
}
