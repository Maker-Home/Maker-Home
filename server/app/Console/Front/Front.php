<?php

declare(strict_types=1);

namespace App\Console\Front;

/**
 * `mh`, the short front of the server's artisan (docs/design.md OPS-14).
 *
 * It runs without booting Laravel. `mh a b [arguments]` runs the artisan command `mh:a:b` where the
 * server's PHP runs ({@see Workplace}); `mh cron tick|list|run-job` runs the scheduler's own commands.
 * The front itself handles the two commands that drive containers, `mh update` and `mh test`, and
 * `mh changelog`, which needs the host's git ({@see ChangelogCommand}). With
 * no arguments on a terminal it shows a menu built from artisan's own list ({@see CommandCatalogue});
 * off a terminal, or with `help`, it prints the help. A group named without its command asks for one on
 * a terminal and lists the group's commands otherwise. A person who chooses "back" returns to the menu.
 * On a production host it runs only as the checkout's owner: run as another account it runs itself again
 * as that one, through sudo, and where it cannot tell which account runs it, it does nothing
 * ({@see Workplace}). A command that checks the dependencies is first handed the browser tests' npm
 * audit where artisan runs where npm is not, and `mh lint` the kept reports the front found fresh
 * ({@see BrowserTestsAudit}).
 */
final readonly class Front
{
    /**
     * @param  CommandCatalogue  $catalogue  The commands artisan knows.
     * @param  Workplace  $workplace  Where artisan runs.
     * @param  Menu  $menu  The menu.
     * @param  UpdateCommand  $update  `mh update`.
     * @param  TestCommand  $test  `mh test`.
     * @param  ChangelogCommand  $changelog  `mh changelog`.
     * @param  HostDetails  $host  Whether a person is at the terminal.
     * @param  Terminal  $terminal  Where the front writes.
     * @param  BrowserTestsAudit  $browserTestsAudit  The npm half of the check of the dependencies.
     */
    public function __construct(
        private CommandCatalogue $catalogue,
        private Workplace $workplace,
        private Menu $menu,
        private UpdateCommand $update,
        private TestCommand $test,
        private ChangelogCommand $changelog,
        private HostDetails $host,
        private Terminal $terminal,
        private BrowserTestsAudit $browserTestsAudit,
    ) {}

    /**
     * Run the front once.
     *
     * @param  list<string>  $arguments  Everything after `mh`.
     * @return int The exit code: the command's own when one ran.
     */
    public function run(array $arguments): int
    {
        $refused = $this->workplace->accountRefusal();
        if ($refused !== null) {
            $this->terminal->error('mh: '.$refused);

            return ExitCode::Error->value;
        }
        $owner = $this->workplace->accountToSwitchTo();
        if ($owner !== null) {
            return $this->workplace->runAs($owner, $arguments);
        }
        try {
            if ($arguments === [] && $this->host->isInteractive()) {
                $chosen = $this->menu->choose($this->catalogue->commands());
                if ($chosen === null) {
                    return ExitCode::Success->value;
                }
                $arguments = $chosen;
            }

            return $this->dispatch($arguments);
        } catch (\RuntimeException $failure) {
            $this->terminal->error('mh: '.$failure->getMessage());

            return ExitCode::Error->value;
        }
    }

    /**
     * Find and run one command.
     *
     * @param  list<string>  $arguments  Everything after `mh`.
     * @return int The exit code.
     *
     * @throws \RuntimeException When artisan cannot list its commands.
     */
    private function dispatch(array $arguments): int
    {
        $first = $arguments[0] ?? null;
        if ($first === null || $first === 'help' || $first === '--help' || $first === '-h') {
            return $this->help();
        }
        if ($first === 'update') {
            return $this->update->run(array_slice($arguments, 1));
        }
        if ($first === 'test') {
            return $this->test->run(array_slice($arguments, 1));
        }
        if ($first === 'changelog') {
            return $this->changelog->run(array_slice($arguments, 1));
        }

        $resolved = $this->catalogue->resolve($arguments);
        if ($resolved !== null) {
            $kept = $this->browserTestsAudit->keptFor($resolved[0]);
            $words = [$resolved[0], ...$resolved[1], ...array_map(static fn (string $audit): string => BrowserTestsAudit::KEPT_OPTION.'='.$audit, $kept)];
            $report = $this->browserTestsAudit->reportFor($resolved[0], $kept);
            if ($report === null) {
                return $this->workplace->artisan($words);
            }
            try {
                return $this->workplace->artisan([...$words, BrowserTestsAudit::OPTION.'='.$report]);
            } finally {
                $this->browserTestsAudit->remove($report);
            }
        }

        $group = $this->catalogue->group($first);
        if ($group === []) {
            $this->terminal->error("mh: there is no command '".implode(' ', $arguments)."'.");
            $this->help();

            return ExitCode::Error->value;
        }
        if (count($arguments) > 1 || ! $this->host->isInteractive()) {
            if (count($arguments) > 1) {
                $this->terminal->error("mh: the group {$first} has no command '{$arguments[1]}'.");
            }
            $this->listCommands($group);

            return count($arguments) > 1 ? ExitCode::Error->value : ExitCode::Success->value;
        }
        $chosen = $this->menu->chooseInGroup($first, $group);
        if ($chosen === null) {
            return $this->run([]);
        }

        return $this->dispatch($chosen);
    }

    /**
     * Print the help: the front's own commands, then every artisan command it can run.
     *
     * When artisan cannot be asked (the containers are down), the help says so and still lists the
     * front's own commands.
     */
    private function help(): int
    {
        $this->terminal->line('mh, the MakerHome command line: mh <group> <command> [arguments] runs artisan mh:<group>:<command>.');
        $this->terminal->line('With no arguments on a terminal it shows a menu.');
        $this->terminal->line();
        foreach (Menu::FRONT_COMMANDS as $words => $description) {
            $this->terminal->line(sprintf('  mh %-28s %s', $words, $description));
        }
        try {
            $commands = $this->catalogue->commands();
        } catch (\RuntimeException $failure) {
            $this->terminal->line();
            $this->terminal->line('The server\'s commands could not be listed: '.$failure->getMessage());

            return ExitCode::Success->value;
        }
        $this->listCommands($commands);

        return ExitCode::Success->value;
    }

    /**
     * Print a list of artisan commands as a person types them.
     *
     * @param  list<ArtisanCommand>  $commands  The commands.
     */
    private function listCommands(array $commands): void
    {
        $this->terminal->line();
        foreach ($commands as $command) {
            $this->terminal->line(sprintf('  mh %-28s %s', implode(' ', $command->words()), $command->description));
        }
    }
}
