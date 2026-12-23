<?php

declare(strict_types=1);

namespace Tests\Unit\Console\Front;

use App\Console\Front\BrowserTestsAudit;
use App\Console\Front\ChangelogCommand;
use App\Console\Front\CommandCatalogue;
use App\Console\Front\Front;
use App\Console\Front\KeptAudits;
use App\Console\Front\Menu;
use App\Console\Front\ProcessOutput;
use App\Console\Front\TestCommand;
use App\Console\Front\UpdateCommand;
use App\Console\Front\Workplace;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\MockClock;
use Tests\Support\FixedHostDetails;
use Tests\Support\MemoryTerminal;
use Tests\Support\RecordingProcessRunner;
use Tests\Support\ScriptedPrompter;

/**
 * `mh`'s front: a command's words to artisan's name, the help, the menu on a terminal, and the commands that
 * are the front's own.
 */
final class FrontTest extends TestCase
{
    private RecordingProcessRunner $processes;

    private MemoryTerminal $terminal;

    public function test_mh_a_then_b_runs_artisan_mh_ab(): void
    {
        $exit = $this->front()->run(['config', 'generate-key', '--key-version=3']);

        $this->assertSame(0, $exit);
        $this->assertSame(['php artisan list --format=json', 'php -d memory_limit=1G artisan mh:config:generate-key --key-version=3'], $this->processes->commandLines());
    }

    public function test_the_commands_exit_code_is_the_fronts(): void
    {
        $this->processes = new RecordingProcessRunner([5], [new ProcessOutput(0, CommandCatalogueTest::listing())]);

        $this->assertSame(5, $this->front()->run(['lint']));
    }

    public function test_off_a_terminal_no_arguments_prints_the_help(): void
    {
        $this->assertSame(0, $this->front()->run([]));

        $help = $this->terminal->output();
        $this->assertStringContainsString('mh update', $help);
        $this->assertStringContainsString('mh test phpunit integration', $help);
        $this->assertStringContainsString('mh config generate-key', $help);
        $this->assertStringContainsString('mh cron tick', $help);
        $this->assertStringNotContainsString('about', $help);
    }

    public function test_the_help_still_prints_when_artisan_cannot_be_asked(): void
    {
        $this->processes = new RecordingProcessRunner([], [new ProcessOutput(1, '')]);

        $this->assertSame(0, $this->front()->run(['help']));
        $this->assertStringContainsString('mh update', $this->terminal->output());
        $this->assertStringContainsString('could not be listed', $this->terminal->output());
    }

    public function test_an_unknown_command_is_an_error_with_the_help(): void
    {
        $this->assertSame(1, $this->front()->run(['nothing']));

        $this->assertStringContainsString("there is no command 'nothing'", $this->terminal->errors());
        $this->assertStringContainsString('mh update', $this->terminal->output());
    }

    public function test_a_group_without_its_command_lists_its_commands_off_a_terminal(): void
    {
        $this->assertSame(0, $this->front()->run(['config']));
        $this->assertStringContainsString('mh config generate-key', $this->terminal->output());

        $this->processes = new RecordingProcessRunner([], [new ProcessOutput(0, CommandCatalogueTest::listing())]);
        $this->assertSame(1, $this->front()->run(['config', 'nothing']));
        $this->assertStringContainsString("has no command 'nothing'", $this->terminal->errors());
    }

    public function test_test_is_the_fronts_own_and_never_asked_of_artisan(): void
    {
        $this->assertSame(0, $this->front()->run(['test']));

        $this->assertSame([], $this->processes->commandLines());
        $this->assertStringContainsString('mh test phpunit', $this->terminal->output());
    }

    public function test_on_a_terminal_the_menu_chooses_a_group_then_a_command(): void
    {
        $prompter = new ScriptedPrompter(['lint', 'lint pint']);
        $exit = $this->front(new FixedHostDetails(['pdo_pgsql'], null, true), $prompter)->run([]);

        $this->assertSame(0, $exit);
        $this->assertSame('php -d memory_limit=1G artisan mh:lint:pint', $this->processes->commandLines()[1]);
    }

    public function test_back_in_the_menu_returns_to_the_groups_and_quit_leaves(): void
    {
        $prompter = new ScriptedPrompter(['lint', '__back__', '__quit__']);

        $this->assertSame(0, $this->front(new FixedHostDetails(['pdo_pgsql'], null, true), $prompter)->run([]));
        $this->assertCount(3, $prompter->asked());
        $this->assertSame(['php artisan list --format=json'], $this->processes->commandLines());
    }

    public function test_a_group_that_is_itself_a_command_runs_without_asking(): void
    {
        $prompter = new ScriptedPrompter([]);

        $this->front(new FixedHostDetails(['pdo_pgsql'], null, true), $prompter)->run(['lint', '--fix']);

        $this->assertSame(['php artisan list --format=json', 'npm --version', 'php -d memory_limit=1G artisan mh:lint --fix'], $this->processes->commandLines(), 'Where artisan runs here and npm is here, artisan runs the audit itself.');
        $this->assertSame([], $prompter->asked());
    }

    public function test_update_is_the_fronts_own_and_never_asked_of_artisan_by_its_name(): void
    {
        $this->processes = new RecordingProcessRunner([], [new ProcessOutput(0, 'local')]);
        $checkout = sys_get_temp_dir().'/frontCheckout'.bin2hex(random_bytes(4));

        $this->assertSame(0, $this->front(null, null, $checkout)->run(['update']));
        $this->assertSame([
            'php -r echo (string) getenv("MH_ENVIRONMENT");',
            'git pull --ff-only',
            'php -d memory_limit=1G artisan mh:db:upgrade',
            'docker compose up -d mh-worker mh-long-worker',
            'docker compose restart mh-worker mh-long-worker',
        ], $this->processes->commandLines());
        $this->assertStringContainsString('Update complete.', $this->terminal->output());
    }

    public function test_on_a_terminal_a_group_without_its_command_asks_for_one(): void
    {
        $prompter = new ScriptedPrompter(['config generate-key']);

        $this->front(new FixedHostDetails(['pdo_pgsql'], null, true), $prompter)->run(['config']);

        $this->assertSame('php -d memory_limit=1G artisan mh:config:generate-key', $this->processes->commandLines()[1]);
        $this->assertSame('mh config', $prompter->asked()[0]['label']);
    }

    public function test_the_menus_update_in_production_runs_with_no_person_given_and_records_the_host_user(): void
    {
        $this->processes = new RecordingProcessRunner([], [
            new ProcessOutput(0, CommandCatalogueTest::listing()),
            new ProcessOutput(0, 'production'),
            new ProcessOutput(0, "refs/heads/main\n"),
            new ProcessOutput(0, "origin/main\n"),
            new ProcessOutput(0, str_repeat('a', 40)."\n"),
            new ProcessOutput(0, ''),
            new ProcessOutput(0, "312 migrations applied, 0 pending.\n"),
            new ProcessOutput(0, str_repeat('b', 40)."\n"),
        ]);
        $checkout = sys_get_temp_dir().'/frontCheckout'.bin2hex(random_bytes(4));
        mkdir($checkout.'/production', 0700, true);
        $prompter = new ScriptedPrompter(['update']);

        $exit = $this->front(new FixedHostDetails(['pdo_pgsql'], '1000:1000', true, [], 'app1', 'admin as makerhome'), $prompter, $checkout)->run([]);

        $this->assertSame(0, $exit, $this->terminal->errors());
        $this->assertCount(1, $prompter->asked(), 'Nobody is asked for a person.');
        $this->assertNotContains('php -d memory_limit=1G artisan mh:backup:run', $this->processes->commandLines(), 'The menu asks for no backup.');
        $this->assertStringEndsWith(', with no backup, by admin as makerhome on app1'."\n", (string) file_get_contents($checkout.'/'.UpdateCommand::HISTORY_FILE));
    }

    public function test_on_a_production_host_as_another_account_than_the_checkouts_owner_mh_runs_itself_again_as_the_owner_through_sudo(): void
    {
        $checkout = sys_get_temp_dir().'/frontCheckout'.bin2hex(random_bytes(4));
        mkdir($checkout);
        $owner = (int) fileowner($checkout);
        $this->processes = new RecordingProcessRunner([5]);

        $this->assertSame(5, $this->productionFront(new FixedHostDetails([], ($owner + 1).':0'), $checkout)->run(['db', 'status']), 'The exit code is the one of mh as the owner, or sudo\'s refusal.');
        $owned = posix_getpwuid($owner);
        $this->assertSame(['sudo -u '.(is_array($owned) ? $owned['name'] : '#'.$owner).' -H -- php '.$checkout.'/mh db status'], $this->processes->commandLines());
        $this->assertSame($checkout, $this->processes->runs()[0]['workingDirectory'], 'A folder outside the checkout is left for its root.');

        $this->processes = new RecordingProcessRunner;
        $this->assertSame(1, $this->productionFront(new FixedHostDetails([], null), $checkout)->run(['db', 'status']));
        $this->assertSame([], $this->processes->commandLines(), 'Where it cannot tell who runs it, nothing runs.');
        $this->assertStringContainsString('posix extension', $this->terminal->errors());
    }

    /**
     * The front on a production host whose checkout is the one given.
     *
     * @param  FixedHostDetails  $host  The pretend host.
     * @param  string  $checkout  The checkout's root.
     */
    private function productionFront(FixedHostDetails $host, string $checkout): Front
    {
        $workplace = new Workplace($host, $this->processes, $checkout, true);

        return new Front(
            new CommandCatalogue($workplace),
            $workplace,
            new Menu(new ScriptedPrompter([])),
            new UpdateCommand($workplace, $this->processes, $this->terminal->terminal, new MockClock('2030-06-01 12:00:00', 'UTC')),
            new TestCommand($workplace, $host, $this->terminal->terminal, null),
            new ChangelogCommand($workplace, $this->processes, $this->terminal->terminal, new MockClock('2030-06-01 12:00:00', 'UTC')),
            $host,
            $this->terminal->terminal,
            new BrowserTestsAudit($workplace, $this->processes, $host, new KeptAudits($checkout, new MockClock)),
        );
    }

    /**
     * Line up a host with the driver, artisan's sample listing, and a terminal in memory.
     */
    #[\Override]
    protected function setUp(): void
    {
        $this->processes = new RecordingProcessRunner([], [new ProcessOutput(0, CommandCatalogueTest::listing())]);
        $this->terminal = new MemoryTerminal;
    }

    /**
     * The front over the test's pretend host.
     *
     * @param  ?FixedHostDetails  $host  The host; one with the driver and no terminal when null.
     * @param  ?ScriptedPrompter  $prompter  The person's answers.
     * @param  string  $checkout  The checkout's root.
     */
    private function front(?FixedHostDetails $host = null, ?ScriptedPrompter $prompter = null, string $checkout = '/checkout'): Front
    {
        $host ??= new FixedHostDetails(['pdo_pgsql']);
        $workplace = new Workplace($host, $this->processes, $checkout);
        $catalogue = new CommandCatalogue($workplace);
        $terminal = $this->terminal->terminal;

        return new Front(
            $catalogue,
            $workplace,
            new Menu($prompter ?? new ScriptedPrompter([])),
            new UpdateCommand($workplace, $this->processes, $terminal, new MockClock('2030-06-01 12:00:00', 'UTC')),
            new TestCommand($workplace, $host, $terminal, null),
            new ChangelogCommand($workplace, $this->processes, $terminal, new MockClock('2030-06-01 12:00:00', 'UTC')),
            $host,
            $terminal,
            new BrowserTestsAudit($workplace, $this->processes, $host, new KeptAudits($checkout, new MockClock)),
        );
    }
}
