<?php

declare(strict_types=1);

namespace Tests\Unit\Console\Front;

use App\Console\Front\BrowserTestRunner;
use App\Console\Front\Menu;
use App\Console\Front\ProcessOutput;
use App\Console\Front\TestCommand;
use App\Console\Front\Workplace;
use PHPUnit\Framework\TestCase;
use Tests\Support\FixedHostDetails;
use Tests\Support\MemoryTerminal;
use Tests\Support\RecordingProcessRunner;

/**
 * `mh test`: which suites each word runs, where and in how many runs, how the runs are dealt out and added up,
 * and what a failure stops (docs/codingStandards.md, How tests are run).
 */
final class TestCommandTest extends TestCase
{
    private string $checkout;

    public function test_unit_and_integration_name_the_unit_and_feature_suites_without_coverage(): void
    {
        $processes = new RecordingProcessRunner;
        $test = $this->command($processes, new FixedHostDetails(['pdo_pgsql', 'xdebug']));

        $this->assertSame(0, $test->run(['phpunit', 'unit']));
        $this->assertSame(0, $test->run(['phpunit', 'integration', '--filter', 'KeyringTest']));
        // The unit suite's files are listed first, to be run beside each other; none come back here.
        $this->assertSame([
            'php vendor/bin/phpunit --list-test-files --testsuite Unit',
            'php vendor/bin/phpunit --testsuite Unit',
            'php vendor/bin/phpunit --testsuite Feature --filter KeyringTest',
        ], $processes->commandLines());
        $this->assertSame($this->checkout.'/server', $processes->runs()[1]['workingDirectory']);
    }

    public function test_the_whole_run_asks_for_coverage_with_the_option_where_a_driver_is_there(): void
    {
        $processes = new RecordingProcessRunner;
        $terminal = new MemoryTerminal;
        $this->command($processes, new FixedHostDetails(['pdo_pgsql', 'xdebug']), $terminal)->run(['phpunit', '--coverage']);

        $this->assertSame(['php vendor/bin/phpunit --coverage-html tests/coverage --coverage-cobertura tests/coverage/cobertura.xml'], $processes->commandLines());
        $this->assertSame(['XDEBUG_MODE' => 'coverage'], $processes->runs()[0]['environment']);
        $this->assertStringContainsString('Coverage reports: server/tests/coverage/index.html and server/tests/coverage/cobertura.xml', $terminal->output());
    }

    public function test_without_a_driver_the_option_says_so_and_the_run_has_no_coverage(): void
    {
        $processes = new RecordingProcessRunner;
        $terminal = new MemoryTerminal;
        $this->command($processes, new FixedHostDetails(['pdo_pgsql']), $terminal)->run(['phpunit', '--coverage']);

        $this->assertSame(['php vendor/bin/phpunit'], $processes->commandLines());
        $this->assertStringContainsString('no coverage driver', $terminal->output());
    }

    public function test_a_failing_suite_stops_the_run_with_its_exit_code(): void
    {
        mkdir($this->checkout.'/referenceFrontend');
        touch($this->checkout.'/referenceFrontend/phpunit.xml');
        $processes = new RecordingProcessRunner([2]);

        $this->assertSame(2, $this->command($processes, new FixedHostDetails(['pdo_pgsql']))->run(['phpunit', 'integration']));
        $this->assertCount(1, $processes->runs());
    }

    public function test_the_frontends_suites_run_after_the_servers(): void
    {
        mkdir($this->checkout.'/referenceFrontend');
        touch($this->checkout.'/referenceFrontend/phpunit.xml');
        $processes = new RecordingProcessRunner;

        $this->command($processes, new FixedHostDetails(['pdo_pgsql', ...Workplace::FRONTEND_EXTENSIONS], environment: ['MH_ENVIRONMENT' => 'local']))->run(['phpunit', 'integration']);

        $this->assertSame($this->checkout.'/referenceFrontend', $processes->runs()[2]['workingDirectory']);
        $this->assertSame(['php vendor/bin/phpunit --list-test-files --testsuite Feature', 'php vendor/bin/phpunit --testsuite Feature'], array_slice($processes->commandLines(), 1));
    }

    public function test_on_a_machine_that_cannot_run_them_the_frontends_suites_run_in_its_container_with_coverage(): void
    {
        mkdir($this->checkout.'/referenceFrontend');
        touch($this->checkout.'/referenceFrontend/phpunit.xml');
        $processes = new RecordingProcessRunner;

        $this->command($processes, new FixedHostDetails([], '1000:1000'))->run(['phpunit', '--coverage']);

        $this->assertSame(
            'docker compose exec -T --user 1000:1000 -e HOME=/tmp -e XDEBUG_MODE=coverage -w /opt/makerhome/referenceFrontend mh-frontend php vendor/bin/phpunit --coverage-html tests/coverage --coverage-cobertura tests/coverage/cobertura.xml',
            $processes->commandLines()[1],
        );
    }

    public function test_the_servers_suites_in_its_container_are_told_the_host_and_the_account_at_the_terminal(): void
    {
        mkdir($this->checkout.'/referenceFrontend');
        touch($this->checkout.'/referenceFrontend/phpunit.xml');
        $processes = new RecordingProcessRunner;

        $this->command($processes, new FixedHostDetails([], '1000:1000', false, [], 'server-host', 'operator'))->run(['phpunit', 'integration']);

        $this->assertSame([
            'docker compose exec -T --user 1000:1000 -e HOME=/tmp -e MH_IN_CONTAINER=1 -e MH_OPERATOR_HOST=server-host -e MH_OPERATOR_ACCOUNT=operator -w /opt/makerhome/server mh-server php vendor/bin/phpunit --testsuite Feature',
            'docker compose exec -T --user 1000:1000 -e HOME=/tmp -w /opt/makerhome/referenceFrontend mh-frontend php vendor/bin/phpunit --list-test-files --testsuite Feature',
            'docker compose exec -T --user 1000:1000 -e HOME=/tmp -w /opt/makerhome/referenceFrontend mh-frontend php vendor/bin/phpunit --testsuite Feature',
        ], $processes->commandLines());
    }

    public function test_the_servers_suites_run_here_are_told_nothing_of_the_terminal(): void
    {
        $processes = new RecordingProcessRunner;

        $this->command($processes, new FixedHostDetails(['pdo_pgsql'], '1000:1000', false, [], 'server-host', 'operator'))->run(['phpunit', 'unit']);

        $this->assertSame([], $processes->runs()[0]['environment']);
    }

    public function test_a_frontend_lock_file_newer_than_its_packages_installs_them_where_its_suites_run(): void
    {
        mkdir($this->checkout.'/referenceFrontend/vendor/composer', 0700, true);
        touch($this->checkout.'/referenceFrontend/phpunit.xml');
        touch($this->checkout.'/referenceFrontend/vendor/composer/installed.json', time() - 60);
        touch($this->checkout.'/referenceFrontend/composer.lock');
        $processes = new RecordingProcessRunner;

        $this->command($processes, new FixedHostDetails([], '1000:1000'))->run(['phpunit', 'unit']);

        $this->assertContains('docker compose exec -T --user 1000:1000 -e HOME=/tmp -w /opt/makerhome/referenceFrontend mh-frontend composer install --no-interaction', $processes->commandLines());
    }

    public function test_an_install_that_changes_nothing_is_not_made_again_on_the_next_run(): void
    {
        mkdir($this->checkout.'/referenceFrontend/vendor/composer', 0700, true);
        touch($this->checkout.'/referenceFrontend/phpunit.xml');
        touch($this->checkout.'/referenceFrontend/vendor/composer/installed.json', time() - 60);
        touch($this->checkout.'/referenceFrontend/composer.lock');
        $install = 'docker compose exec -T --user 1000:1000 -e HOME=/tmp -w /opt/makerhome/referenceFrontend mh-frontend composer install --no-interaction';

        $first = new RecordingProcessRunner;
        $this->command($first, new FixedHostDetails([], '1000:1000'))->run(['phpunit', 'unit']);
        clearstatcache();
        $second = new RecordingProcessRunner;
        $this->command($second, new FixedHostDetails([], '1000:1000'))->run(['phpunit', 'unit']);

        $this->assertContains($install, $first->commandLines());
        $this->assertNotContains($install, $second->commandLines());
    }

    public function test_sandbox_runs_only_the_sandbox_group(): void
    {
        $processes = new RecordingProcessRunner;
        $this->command($processes, new FixedHostDetails(['pdo_pgsql']))->run(['sandbox']);

        $this->assertSame(['php vendor/bin/phpunit --group sandbox'], $processes->commandLines());
    }

    public function test_stage_runs_only_the_stage_group_and_is_named_in_the_help_and_the_menu(): void
    {
        $processes = new RecordingProcessRunner;
        $terminal = new MemoryTerminal;
        $command = $this->command($processes, new FixedHostDetails(['pdo_pgsql']), $terminal);

        $command->run(['stage']);
        $command->run([]);

        $this->assertSame(['php vendor/bin/phpunit --group stage'], $processes->commandLines());
        $this->assertStringContainsString('mh test stage', $terminal->output());
        $this->assertArrayHasKey('test stage', Menu::FRONT_COMMANDS);
    }

    public function test_rules_runs_each_rule_test_of_both_projects_as_a_run_of_its_own_beside_each_other_and_says_all_hold(): void
    {
        mkdir($this->checkout.'/referenceFrontend');
        touch($this->checkout.'/referenceFrontend/phpunit.xml');
        $processes = new RecordingProcessRunner([], [
            $this->fileListing($this->checkout.'/server/tests/Unit/Api/RouteWalkTest.php', $this->checkout.'/server/tests/Feature/Api/EveryRecordTest.php'),
            $this->fileListing($this->checkout.'/referenceFrontend/tests/Feature/WordsTest.php'),
        ], ["PHPUnit 13.4.6 by Sebastian Bergmann and contributors.\n\nOK (2 tests, 9 assertions)\n"]);
        $terminal = new MemoryTerminal;

        $exit = $this->command($processes, new FixedHostDetails(['pdo_pgsql', ...Workplace::FRONTEND_EXTENSIONS], environment: ['MH_ENVIRONMENT' => 'local'], processors: 2), $terminal)->run(['rules']);

        $this->assertSame(0, $exit);
        $choose = '--group rules --exclude-group sandbox --exclude-group stage';
        // The server's tests with a database start first, since they are the long ones.
        $this->assertSame([
            "php vendor/bin/phpunit --list-test-files {$choose}",
            "php vendor/bin/phpunit --list-test-files {$choose}",
            "php vendor/bin/phpunit --no-progress {$choose} tests/Feature/Api/EveryRecordTest.php",
            "php vendor/bin/phpunit --no-progress {$choose} tests/Unit/Api/RouteWalkTest.php",
            "php vendor/bin/phpunit --no-progress {$choose} tests/Feature/WordsTest.php",
        ], $processes->commandLines());
        $this->assertSame([2], $processes->atOnce());
        $this->assertSame($this->checkout.'/referenceFrontend', $processes->runs()[4]['workingDirectory']);
        // One line a run that holds, and none of its own lines.
        $this->assertMatchesRegularExpression('#^Running 3 rule test runs, 2 at once\.\nserver/tests/Feature/Api/EveryRecordTest\.php: holds in \d+\.\ds\nserver/tests/Unit/Api/RouteWalkTest\.php: holds in \d+\.\ds\nreferenceFrontend/tests/Feature/WordsTest\.php: holds in \d+\.\ds\n3 rule test runs ran in \d+\.\ds\.\nmh test rules: all hold\.\n$#', $terminal->output());
        $this->assertStringNotContainsString('PHPUnit', $terminal->output());
    }

    public function test_rules_runs_every_rule_test_after_one_fails_and_names_those_that_failed(): void
    {
        $processes = new RecordingProcessRunner([1, 2, 0], [
            $this->fileListing('/opt/makerhome/server/tests/Feature/Permissions/RefusalRuleTest.php', '/opt/makerhome/server/tests/Unit/Api/RouteWalkTest.php', '/opt/makerhome/server/tests/Feature/Api/EveryRecordTest.php'),
        ], ["1) Tests\\Feature\\Permissions\\RefusalRuleTest::test_refusals\nFAILURES!\n", "1) Tests\\Feature\\Api\\EveryRecordTest::test_every_record\nFAILURES!\n", "OK (1 test, 1 assertion)\n"]);
        $terminal = new MemoryTerminal;

        $exit = $this->command($processes, new FixedHostDetails(['pdo_pgsql']), $terminal)->run(['rules']);

        $this->assertSame(1, $exit);
        $this->assertCount(4, $processes->runs());
        $this->assertStringEndsWith("mh test rules: failed: server/tests/Feature/Permissions/RefusalRuleTest.php, server/tests/Feature/Api/EveryRecordTest.php.\n", $terminal->output());
        // A failed run's lines whole, then its line.
        $this->assertMatchesRegularExpression('#^1\) Tests\\\\Feature\\\\Permissions\\\\RefusalRuleTest::test_refusals\nFAILURES!\nserver/tests/Feature/Permissions/RefusalRuleTest\.php: failed in \d+\.\ds$#m', $terminal->output());
        $this->assertStringNotContainsString('OK (1 test', $terminal->output());
        $this->assertArrayHasKey('test rules', Menu::FRONT_COMMANDS);
    }

    public function test_rules_runs_each_test_of_a_slow_class_as_a_run_of_its_own_unless_one_depends_on_another(): void
    {
        mkdir($this->checkout.'/server/tests/Feature', 0700, true);
        $slow = "#[Group('slow')]\nfinal class %s\n{\n    public function test_one(): void {}\n\n    %s\n    public function test_two(): void {}\n}\n";
        file_put_contents($this->checkout.'/server/tests/Feature/WalkTest.php', sprintf($slow, 'WalkTest', ''));
        file_put_contents($this->checkout.'/server/tests/Feature/ChainTest.php', sprintf($slow, 'ChainTest', "#[Depends('test_one')]"));
        file_put_contents($this->checkout.'/server/tests/Feature/QuickTest.php', "final class QuickTest\n{\n    public function test_one(): void {}\n\n    public function test_two(): void {}\n}\n");
        $processes = new RecordingProcessRunner([0, 1, 0, 0], [
            $this->fileListing($this->checkout.'/server/tests/Feature/QuickTest.php', $this->checkout.'/server/tests/Feature/WalkTest.php', $this->checkout.'/server/tests/Feature/ChainTest.php'),
        ]);
        $terminal = new MemoryTerminal;

        $exit = $this->command($processes, new FixedHostDetails(['pdo_pgsql'], environment: ['MH_ENVIRONMENT' => 'local'], processors: 8), $terminal)->run(['rules']);

        $this->assertSame(1, $exit);
        $choose = '--group rules --exclude-group sandbox --exclude-group stage';
        // The slow classes start first, the one whose tests depend on each other run whole.
        $this->assertSame([
            "php vendor/bin/phpunit --list-test-files {$choose}",
            "php vendor/bin/phpunit --no-progress {$choose} --filter /::test_one\\b/ tests/Feature/WalkTest.php",
            "php vendor/bin/phpunit --no-progress {$choose} --filter /::test_two\\b/ tests/Feature/WalkTest.php",
            "php vendor/bin/phpunit --no-progress {$choose} tests/Feature/ChainTest.php",
            "php vendor/bin/phpunit --no-progress {$choose} tests/Feature/QuickTest.php",
        ], $processes->commandLines());
        $this->assertStringContainsString("Running 4 rule test runs, 4 at once.\n", $terminal->output());
        $this->assertStringEndsWith("mh test rules: failed: server/tests/Feature/WalkTest.php::test_two.\n", $terminal->output());
    }

    public function test_the_frontends_suites_run_their_classes_beside_each_other_in_runs_of_about_equal_size_and_add_up_the_counts(): void
    {
        $this->frontendTests(['ATest.php' => 300, 'BTest.php' => 200, 'CTest.php' => 150]);
        $front = $this->checkout.'/referenceFrontend';
        $processes = new RecordingProcessRunner([], [
            $this->fileListing("{$front}/tests/Feature/ATest.php", "{$front}/tests/Feature/BTest.php", "{$front}/tests/Feature/CTest.php"),
        ], ["PHPUnit 13.\n\nOK (3 tests, 5 assertions)\n", "PHPUnit 13.\n\nOK, but some tests were skipped!\nTests: 4, Assertions: 6, Skipped: 1.\n"]);
        $terminal = new MemoryTerminal;

        $exit = $this->frontendOnly($processes, $terminal)->run(['phpunit', 'integration']);

        $this->assertSame(0, $exit);
        $this->assertSame([
            'php vendor/bin/phpunit --list-test-files --testsuite Feature',
            'php vendor/bin/phpunit --no-progress tests/Feature/ATest.php',
            'php vendor/bin/phpunit --no-progress tests/Feature/BTest.php tests/Feature/CTest.php',
        ], $processes->commandLines());
        $this->assertSame([2], $processes->atOnce());
        $this->assertSame($front, $processes->runs()[1]['workingDirectory']);
        $this->assertStringContainsString("3 test classes in 2 runs, 2 at once.\n", $terminal->output());
        $this->assertStringEndsWith("Tests: 7, Assertions: 11, Skipped: 1.\nOK\n", $terminal->output());
    }

    public function test_a_failing_run_of_the_frontend_is_written_whole_every_run_still_runs_and_the_failed_classes_are_named(): void
    {
        $this->frontendTests(['ATest.php' => 300, 'BTest.php' => 200, 'CTest.php' => 150]);
        $front = $this->checkout.'/referenceFrontend';
        $failure = "PHPUnit 13.\n\nThere was 1 failure:\n\n1) Tests\\Feature\\ATest::test_one\nThe page said no.\n\nFAILURES!\nTests: 2, Assertions: 2, Failures: 1.";
        $processes = new RecordingProcessRunner([1, 255], [
            $this->fileListing("{$front}/tests/Feature/ATest.php", "{$front}/tests/Feature/BTest.php", "{$front}/tests/Feature/CTest.php"),
        ], [$failure, "PHP Fatal error: out of memory\n"]);
        $terminal = new MemoryTerminal;

        $exit = $this->frontendOnly($processes, $terminal)->run(['phpunit', 'integration']);

        $this->assertSame(255, $exit);
        $this->assertCount(3, $processes->runs());
        $this->assertStringContainsString("A run failed in 0.0s: tests/Feature/ATest.php\n{$failure}\n", $terminal->output());
        // A run that stopped before it named a test is named by all its files.
        $this->assertStringContainsString("A run failed in 0.0s: tests/Feature/BTest.php, tests/Feature/CTest.php\nPHP Fatal error: out of memory\n", $terminal->output());
        $this->assertStringEndsWith("Tests: 2, Assertions: 2, Failures: 1.\nFAILURES! Failed: tests/Feature/ATest.php, tests/Feature/BTest.php, tests/Feature/CTest.php.\n", $terminal->output());
    }

    public function test_a_filter_or_a_group_is_passed_on_to_each_run_of_the_frontend_and_a_file_or_another_option_runs_as_one(): void
    {
        $this->frontendTests(['ATest.php' => 300, 'BTest.php' => 200]);
        $front = $this->checkout.'/referenceFrontend';
        $processes = new RecordingProcessRunner([], [
            $this->fileListing("{$front}/tests/Feature/ATest.php", "{$front}/tests/Feature/BTest.php"),
            $this->fileListing("{$front}/tests/Feature/ATest.php"),
        ]);
        $test = $this->frontendOnly($processes);

        $test->run(['phpunit', '--filter', 'Pages', '--group=rules', 'tests/Feature']);
        $test->run(['phpunit', 'unit', '--group', 'slow']);
        $test->run(['phpunit', 'tests/Feature/ATest.php']);
        $test->run(['phpunit', 'unit', '--stop-on-failure']);

        $this->assertSame([
            'php vendor/bin/phpunit --list-test-files --filter Pages --group=rules tests/Feature',
            'php vendor/bin/phpunit --no-progress --filter Pages --group=rules tests/Feature/ATest.php',
            'php vendor/bin/phpunit --no-progress --filter Pages --group=rules tests/Feature/BTest.php',
            // A choice that holds one file is run as one.
            'php vendor/bin/phpunit --list-test-files --testsuite Unit --group slow',
            'php vendor/bin/phpunit --testsuite Unit --group slow',
            'php vendor/bin/phpunit tests/Feature/ATest.php',
            'php vendor/bin/phpunit --testsuite Unit --stop-on-failure',
        ], $processes->commandLines());
    }

    public function test_the_servers_unit_suite_alone_runs_beside_each_other_told_the_terminal_and_its_integration_suite_in_one_run_is_one(): void
    {
        mkdir($this->checkout.'/referenceFrontend');
        touch($this->checkout.'/referenceFrontend/phpunit.xml');
        $processes = new RecordingProcessRunner([], [
            $this->fileListing('/opt/makerhome/server/tests/Unit/PublicIdTest.php', '/opt/makerhome/server/plugins/examplePlugin/tests/ExampleTest.php'),
        ], ["OK (2 tests, 2 assertions)\n", "OK (1 test, 1 assertion)\n"]);
        $terminal = new MemoryTerminal;
        $test = $this->command($processes, new FixedHostDetails([], '1000:1000', false, [], 'server-host', 'operator', processors: 4), $terminal);

        $this->assertSame(0, $test->run(['phpunit', 'server', 'unit']));
        $this->assertSame(0, $test->run(['phpunit', 'server', 'integration', '--runs', '1']));

        $server = 'docker compose exec -T --user 1000:1000 -e HOME=/tmp -e MH_IN_CONTAINER=1 -e MH_OPERATOR_HOST=server-host -e MH_OPERATOR_ACCOUNT=operator -w /opt/makerhome/server mh-server php vendor/bin/phpunit';
        $this->assertSame([
            "{$server} --no-progress tests/Unit/PublicIdTest.php",
            "{$server} --no-progress plugins/examplePlugin/tests/ExampleTest.php",
            "{$server} --testsuite Feature",
        ], array_slice($processes->commandLines(), 1));
        $this->assertStringContainsString("Tests: 3, Assertions: 3.\nOK\n", $terminal->output());
    }

    public function test_the_integration_suite_runs_in_runs_beside_each_other_dealt_out_by_the_record_adds_them_up_and_keeps_the_logs_in_the_folder_of_its_shape(): void
    {
        copy(dirname(__DIR__, 4).'/phpunit.xml', $this->checkout.'/server/phpunit.xml');
        mkdir($this->checkout.'/server/storage/testing/runs/default', 0700, true);
        file_put_contents($this->checkout.'/server/storage/testing/runs/default/1.log', 'The default run\'s log.');
        file_put_contents($this->checkout.'/server/storage/testing/featureTiming.xml', '<testsuites><testsuite name="Feature">'
            .'<testcase name="test_one" class="Tests\Feature\ATest" time="50"/><testcase name="test_one" class="Tests\Feature\BTest" time="20"/>'
            .'<testcase name="test_one" class="Tests\Feature\CTest" time="20"/></testsuite></testsuites>');
        $failure = "There was 1 failure:\n\n1) Tests\\Feature\\CTest::test_one with data set \"a\"\nThe page said no.\n\nFAILURES!\nTests: 1, Assertions: 1, Failures: 1.\n";
        $processes = new RecordingProcessRunner([0, 1], [
            $this->listing('Tests\\Feature\\ATest::test_one', 'Tests\\Feature\\BTest::test_one', 'Tests\\Feature\\CTest::test_one"a"', 'Tests\\Feature\\CTest::test_one"b"'),
        ], ["OK (1 test, 4 assertions)\n", $failure]);
        $terminal = new MemoryTerminal;

        $exit = $this->command($processes, new FixedHostDetails(['pdo_pgsql'], processors: 4), $terminal)->run(['phpunit', 'server', 'integration', '--group', 'slow']);

        $this->assertSame(1, $exit);
        $lines = $processes->commandLines();
        $this->assertSame('php vendor/bin/phpunit --list-tests --testsuite Feature --group slow', $lines[0]);
        $this->assertMatchesRegularExpression('#^php vendor/bin/phpunit --configuration storage/testing/phpunit\.[\w-]+\.1\.xml --no-progress --log-junit storage/testing/runs/slow/1\.xml --group slow$#', $lines[1]);
        $this->assertMatchesRegularExpression('#--configuration storage/testing/phpunit\.[\w-]+\.2\.xml .*runs/slow/2\.xml --group slow$#', $lines[2]);
        // The written configurations go when the runs end.
        $this->assertSame([], glob($this->checkout.'/server/storage/testing/phpunit.*'));
        $this->assertSame($failure, file_get_contents($this->checkout.'/server/storage/testing/runs/slow/2.log'));
        $this->assertSame('The default run\'s log.', file_get_contents($this->checkout.'/server/storage/testing/runs/default/1.log'), 'A slow run leaves the default run\'s logs.');
        $output = $terminal->output();
        $this->assertStringContainsString('3 test classes of the integration suite in 2 runs beside each other, dealt out by the time each took in the last run.', $output);
        $this->assertStringContainsString("Run 1: OK (1 test, 4 assertions) in 0.0s\nRun 2: Tests: 1, Assertions: 1, Failures: 1. in 0.0s\n", $output);
        $this->assertStringEndsWith("Tests: 2, Assertions: 5, Failures: 1, Errors: 0.\nFAILURES!\n  Tests\\Feature\\CTest::test_one with data set \"a\" (server/storage/testing/runs/slow/2.log)\n", $output);
    }

    public function test_a_shard_runs_its_slice_of_the_integration_suite_and_leaves_its_coverage_unmerged(): void
    {
        copy(dirname(__DIR__, 4).'/phpunit.xml', $this->checkout.'/server/phpunit.xml');
        $classes = array_map(static fn (string $letter): string => "Tests\\Feature\\{$letter}Test::test_one", ['A', 'B', 'C', 'D', 'E', 'F']);
        $processes = new RecordingProcessRunner([], [$this->listing(...$classes), $this->listing(...$classes)], ["OK (1 test, 1 assertion)\n", "OK (1 test, 1 assertion)\n"]);
        $terminal = new MemoryTerminal;
        $test = $this->command($processes, new FixedHostDetails(['pdo_pgsql', 'xdebug'], processors: 4), $terminal);

        $this->assertSame(0, $test->run(['phpunit', 'server', 'integration', '--shard', '2/6']));
        $this->assertSame(0, $test->run(['phpunit', 'server', 'integration', '--coverage', '--shard=2/6']));

        $lines = $processes->commandLines();
        $this->assertCount(4, $lines);
        // Six classes of one test each: the slice holds one of them, in one run.
        $this->assertStringEndsWith('--coverage-php storage/testing/runs/default/1.cov', $lines[3]);
        $output = $terminal->output();
        $this->assertStringContainsString('1 test classes of the integration suite in 1 runs beside each other, slice 2 of 6, dealt out by their number of tests.', $output);
        $this->assertStringContainsString('Coverage of this slice: server/storage/testing/runs/default/*.cov, merged with the other slices by tests/mergeCoverage.php.', $output);
        $this->assertStringNotContainsString('Coverage reports:', $output);
    }

    public function test_a_shard_that_is_not_a_slice_or_has_no_integration_run_to_slice_is_refused(): void
    {
        $processes = new RecordingProcessRunner;
        $terminal = new MemoryTerminal;
        $test = $this->command($processes, new FixedHostDetails(['pdo_pgsql'], processors: 4), $terminal);

        foreach (['0/6', '7/6', 'a/b', '3'] as $value) {
            $this->assertSame(1, $test->run(['phpunit', 'integration', '--shard', $value]));
            $this->assertStringContainsString("mh test: --shard takes a slice as N/K with 1 <= N <= K, not '{$value}'.", $terminal->errors());
        }
        $this->assertSame(1, $test->run(['phpunit', 'unit', '--shard', '1/2']));
        $this->assertStringContainsString("mh test: --shard slices the server's integration suite, which these arguments do not run.", $terminal->errors());
        $this->assertSame([], $processes->commandLines());
    }

    public function test_the_default_run_leaves_the_stage_group_out(): void
    {
        $configuration = simplexml_load_file(dirname(__DIR__, 4).'/phpunit.xml');

        $this->assertNotFalse($configuration);
        $this->assertContains('stage', array_map(strval(...), $configuration->xpath('/phpunit/groups/exclude/group') ?: []));
    }

    public function test_with_both_projects_a_filter_only_the_server_matches_runs_the_server_alone(): void
    {
        $processes = new RecordingProcessRunner([], [$this->listing('Tests\\Unit\\PublicIdTest::test_one'), $this->listing()]);
        $terminal = new MemoryTerminal;

        $this->assertSame(0, $this->bothProjects($processes, $terminal)->run(['phpunit', 'integration', '--filter', 'PublicIdTest']));
        $this->assertSame([
            'php vendor/bin/phpunit --list-tests --testsuite Feature --filter PublicIdTest',
            'php vendor/bin/phpunit --testsuite Feature --filter PublicIdTest',
            'php vendor/bin/phpunit --list-tests --testsuite Feature --filter PublicIdTest',
        ], $processes->commandLines());
        $this->assertSame($this->checkout.'/referenceFrontend', $processes->runs()[2]['workingDirectory']);
        $this->assertStringContainsString('No test in referenceFrontend matches', $terminal->output());
    }

    public function test_with_both_projects_a_filter_only_the_frontend_matches_skips_the_server_and_runs_the_frontend(): void
    {
        $processes = new RecordingProcessRunner([], [$this->listing(), $this->listing('Tests\\Feature\\PagesTest::test_one')]);
        $terminal = new MemoryTerminal;

        $this->assertSame(0, $this->bothProjects($processes, $terminal)->run(['phpunit', 'integration', '--filter', 'PagesTest']));
        $this->assertSame([
            'php vendor/bin/phpunit --list-tests --testsuite Feature --filter PagesTest',
            'php vendor/bin/phpunit --list-tests --testsuite Feature --filter PagesTest',
            'php vendor/bin/phpunit --list-test-files --testsuite Feature --filter PagesTest',
            'php vendor/bin/phpunit --testsuite Feature --filter PagesTest',
        ], $processes->commandLines());
        $this->assertSame($this->checkout.'/referenceFrontend', $processes->runs()[3]['workingDirectory']);
        $this->assertStringContainsString('No test in server matches', $terminal->output());
    }

    public function test_with_both_projects_sandbox_runs_only_where_the_group_has_tests(): void
    {
        $processes = new RecordingProcessRunner([], [$this->listing('Tests\\Integration\\PluginSandboxTest::test_one'), $this->listing()]);

        $this->assertSame(0, $this->bothProjects($processes)->run(['sandbox']));
        $this->assertSame([
            'php vendor/bin/phpunit --list-tests --group sandbox',
            'php vendor/bin/phpunit --group sandbox',
            'php vendor/bin/phpunit --list-tests --group sandbox',
        ], $processes->commandLines());
    }

    public function test_with_both_projects_a_filter_nothing_matches_fails_and_a_path_one_lacks_skips_it(): void
    {
        $terminal = new MemoryTerminal;
        $nothing = new RecordingProcessRunner([], [$this->listing(), $this->listing()]);

        $this->assertSame(1, $this->bothProjects($nothing, $terminal)->run(['phpunit', '--filter', 'NoSuchTest']));
        $this->assertCount(2, $nothing->runs());
        $this->assertStringContainsString('no project has a test', $terminal->errors());

        $path = new RecordingProcessRunner([], [$this->listing('Tests\\Unit\\PublicIdTest::test_one'), new ProcessOutput(2, "PHPUnit\n\nTest file \"tests/Unit/PublicIdTest.php\" not found\n")]);
        $this->assertSame(0, $this->bothProjects($path, $terminal)->run(['phpunit', 'tests/Unit/PublicIdTest.php']));
        $this->assertSame('php vendor/bin/phpunit tests/Unit/PublicIdTest.php', $path->commandLines()[1]);
        $this->assertCount(3, $path->runs());
        $this->assertStringContainsString('(Test file "tests/Unit/PublicIdTest.php" not found)', $terminal->output());
    }

    public function test_the_browser_tests_say_they_are_not_built_until_the_stage_exists(): void
    {
        $terminal = new MemoryTerminal;

        $this->assertSame(1, $this->command(new RecordingProcessRunner, new FixedHostDetails(['pdo_pgsql']), $terminal)->run(['e2e']));
        $this->assertStringContainsString('has no browser stage', $terminal->errors());
    }

    public function test_all_runs_phpunit_then_the_go_tests_then_the_browser_tests(): void
    {
        $this->goPrograms('referenceReader', 'referenceWallDisplay');
        $stage = $this->stage();
        $processes = new RecordingProcessRunner;
        $host = new FixedHostDetails(['pdo_pgsql'], environment: ['PATH' => $this->goOnPath()]);
        $test = new TestCommand(new Workplace($host, $processes, $this->checkout), $host, (new MemoryTerminal)->terminal, $stage);

        $this->assertSame(0, $test->run(['all']));
        $this->assertSame(0, $test->run(['e2e', 'portal', '--headed']));
        $this->assertSame([[null, []], ['portal', ['--headed']]], $stage->runs);
        $this->assertSame([
            'php vendor/bin/phpunit',
            'go vet ./...',
            'go test ./...',
            'go vet ./...',
            'go test ./...',
        ], $processes->commandLines());
    }

    public function test_all_stops_before_the_browser_tests_when_the_go_tests_fail(): void
    {
        $this->goPrograms('referenceReader', 'referenceWallDisplay');
        $stage = $this->stage();
        $processes = new RecordingProcessRunner([0, 0, 1]);
        $terminal = new MemoryTerminal;
        $host = new FixedHostDetails(['pdo_pgsql'], environment: ['PATH' => $this->goOnPath()]);
        $test = new TestCommand(new Workplace($host, $processes, $this->checkout), $host, $terminal->terminal, $stage);

        $this->assertSame(1, $test->run(['all']));
        $this->assertSame([], $stage->runs);
        $this->assertCount(3, $processes->runs());
        $this->assertStringContainsString('The Go tests failed; the browser tests were not run.', $terminal->errors());
    }

    public function test_go_vets_then_tests_each_go_program_on_this_machine_in_order(): void
    {
        $this->goPrograms('referenceReader', 'referenceWallDisplay');
        $processes = new RecordingProcessRunner;
        $terminal = new MemoryTerminal;

        $this->assertSame(0, $this->goCommand($processes, $terminal)->run(['go']));
        $this->assertSame(['go vet ./...', 'go test ./...', 'go vet ./...', 'go test ./...'], $processes->commandLines());
        $this->assertSame(
            [$this->checkout.'/referenceReader', $this->checkout.'/referenceReader', $this->checkout.'/referenceWallDisplay', $this->checkout.'/referenceWallDisplay'],
            array_column($processes->runs(), 'workingDirectory'),
        );
        $this->assertStringContainsString("Go: referenceReader\n", $terminal->output());
        $this->assertStringContainsString("Go: referenceWallDisplay\n", $terminal->output());
    }

    public function test_go_stops_at_a_failing_vet_and_at_a_failing_test_with_its_exit_code(): void
    {
        $this->goPrograms('referenceReader', 'referenceWallDisplay');
        $vet = new RecordingProcessRunner([2]);
        $test = new RecordingProcessRunner([0, 3]);

        $this->assertSame(2, $this->goCommand($vet)->run(['go']));
        $this->assertSame(['go vet ./...'], $vet->commandLines());
        $this->assertSame(3, $this->goCommand($test)->run(['go']));
        $this->assertSame(['go vet ./...', 'go test ./...'], $test->commandLines());
    }

    public function test_go_without_go_on_the_path_says_so_and_fails(): void
    {
        $this->goPrograms('referenceReader', 'referenceWallDisplay');
        $processes = new RecordingProcessRunner;
        $terminal = new MemoryTerminal;
        $host = new FixedHostDetails(['pdo_pgsql'], environment: ['PATH' => $this->checkout.'/server']);

        $this->assertSame(1, $this->command($processes, $host, $terminal)->run(['go']));
        $this->assertSame([], $processes->runs());
        $this->assertStringContainsString('Go is not installed on this machine. Install Go 1.26 or later to run the Go programs\' tests.', $terminal->errors());
    }

    public function test_go_skips_a_folder_without_a_go_mod(): void
    {
        $this->goPrograms('referenceWallDisplay');
        $processes = new RecordingProcessRunner;
        $terminal = new MemoryTerminal;

        $this->assertSame(0, $this->goCommand($processes, $terminal)->run(['go']));
        $this->assertSame([$this->checkout.'/referenceWallDisplay', $this->checkout.'/referenceWallDisplay'], array_column($processes->runs(), 'workingDirectory'));
        $this->assertStringContainsString('Go: referenceReader has no go.mod; skipped.', $terminal->output());
    }

    public function test_the_usage_and_the_help_name_go(): void
    {
        $terminal = new MemoryTerminal;

        $this->assertSame(0, $this->command(new RecordingProcessRunner, new FixedHostDetails(['pdo_pgsql']), $terminal)->run([]));
        $this->assertStringContainsString('mh test go', $terminal->output());
        $this->assertArrayHasKey('test go', Menu::FRONT_COMMANDS);
    }

    public function test_a_word_that_is_not_a_test_command_is_an_error(): void
    {
        $this->assertSame(1, $this->command(new RecordingProcessRunner, new FixedHostDetails(['pdo_pgsql']))->run(['everything']));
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
     * The command over a host that runs both projects' suites itself, with the frontend's phpunit.xml there.
     *
     * @param  RecordingProcessRunner  $processes  The pretend runner.
     * @param  ?MemoryTerminal  $terminal  Where it writes.
     */
    private function bothProjects(RecordingProcessRunner $processes, ?MemoryTerminal $terminal = null): TestCommand
    {
        if (! is_dir($this->checkout.'/referenceFrontend')) {
            mkdir($this->checkout.'/referenceFrontend');
        }
        touch($this->checkout.'/referenceFrontend/phpunit.xml');

        return $this->command($processes, new FixedHostDetails(['pdo_pgsql', 'xdebug', ...Workplace::FRONTEND_EXTENSIONS], environment: ['MH_ENVIRONMENT' => 'local']), $terminal);
    }

    /**
     * A checkout with the frontend's suites alone, the frontend's test files of the given sizes in its
     * `tests/Feature`, and its phpunit.xml.
     *
     * @param  array<string, int>  $sizes  Each file's name to its size in bytes.
     */
    private function frontendTests(array $sizes): void
    {
        unlink($this->checkout.'/server/phpunit.xml');
        mkdir($this->checkout.'/referenceFrontend/tests/Feature', 0700, true);
        touch($this->checkout.'/referenceFrontend/phpunit.xml');
        foreach ($sizes as $file => $size) {
            file_put_contents($this->checkout.'/referenceFrontend/tests/Feature/'.$file, str_repeat('x', $size));
        }
    }

    /**
     * The command over a two-processor host that runs the frontend's suites itself and has no coverage
     * driver.
     *
     * @param  RecordingProcessRunner  $processes  The pretend runner.
     * @param  ?MemoryTerminal  $terminal  Where it writes.
     */
    private function frontendOnly(RecordingProcessRunner $processes, ?MemoryTerminal $terminal = null): TestCommand
    {
        return $this->command($processes, new FixedHostDetails(Workplace::FRONTEND_EXTENSIONS, environment: ['MH_ENVIRONMENT' => 'local'], processors: 2), $terminal);
    }

    /**
     * A folder in the pretend checkout holding an executable `go`, as a `PATH` that names it.
     */
    private function goOnPath(): string
    {
        $folder = $this->checkout.'/bin';
        if (! is_dir($folder)) {
            mkdir($folder);
        }
        touch($folder.'/go');
        chmod($folder.'/go', 0700);

        return '/nowhere'.PATH_SEPARATOR.$folder;
    }

    /**
     * Each named Go program's folder in the pretend checkout, with its go.mod.
     *
     * @param  string  ...$programs  The folders, from the checkout's root.
     */
    private function goPrograms(string ...$programs): void
    {
        foreach ($programs as $program) {
            mkdir($this->checkout.'/'.$program);
            touch($this->checkout.'/'.$program.'/go.mod');
        }
    }

    /**
     * The command over a host that runs the server itself and has `go` on its path.
     *
     * @param  RecordingProcessRunner  $processes  The pretend runner.
     * @param  ?MemoryTerminal  $terminal  Where it writes.
     */
    private function goCommand(RecordingProcessRunner $processes, ?MemoryTerminal $terminal = null): TestCommand
    {
        return $this->command($processes, new FixedHostDetails(['pdo_pgsql'], environment: ['PATH' => $this->goOnPath()]), $terminal);
    }

    /**
     * A browser stage that records each run and passes.
     *
     * @return BrowserTestRunner&object{runs: list<array{0: ?string, 1: list<string>}>}
     */
    private function stage(): BrowserTestRunner
    {
        return new class implements BrowserTestRunner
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
    }

    /**
     * What `phpunit --list-tests` prints for the given tests; none, for a run that matches nothing.
     *
     * @param  string  ...$tests  Each test's name.
     */
    private function listing(string ...$tests): ProcessOutput
    {
        return new ProcessOutput(0, "PHPUnit 13.\n\nAvailable tests:\n".implode('', array_map(static fn (string $test): string => " - {$test}\n", $tests)));
    }

    /**
     * What `phpunit --list-test-files` prints for the given files.
     *
     * @param  string  ...$files  Each file's path, as PHPUnit prints it.
     */
    private function fileListing(string ...$files): ProcessOutput
    {
        return new ProcessOutput(0, "PHPUnit 13.\n\nAvailable test files:\n".implode('', array_map(static fn (string $file): string => " - {$file}\n", $files)));
    }

    /**
     * The command over a pretend host.
     *
     * @param  RecordingProcessRunner  $processes  The pretend runner.
     * @param  FixedHostDetails  $host  The pretend host.
     * @param  ?MemoryTerminal  $terminal  Where it writes.
     */
    private function command(RecordingProcessRunner $processes, FixedHostDetails $host, ?MemoryTerminal $terminal = null): TestCommand
    {
        return new TestCommand(new Workplace($host, $processes, $this->checkout), $host, ($terminal ?? new MemoryTerminal)->terminal, null);
    }
}
