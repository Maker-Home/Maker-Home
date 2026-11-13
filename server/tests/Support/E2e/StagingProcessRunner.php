<?php

declare(strict_types=1);

namespace Tests\Support\E2e;

use App\Console\Front\E2e\StageState;
use App\Console\Front\E2e\StageStatus;
use App\Console\Front\ProcessOutput;
use App\Console\Front\ProcessRunner;
use App\Console\Front\Workplace;

/**
 * A process runner that starts nothing and plays the stage's part: it records every program it was asked
 * to run, and when asked to start the stage's holder it writes the status a test chose into the run's
 * folder, as the holder would. When asked to run Playwright it writes a report into the folder and, if
 * the holder is to stop, the stopped status, since a real holder stops once the run ends.
 */
final class StagingProcessRunner implements ProcessRunner
{
    /** @var list<list<string>> */
    private array $commands = [];

    /**
     * @param  string  $checkout  The checkout's root on this machine.
     * @param  ?StageStatus  $whenStarted  What the holder says once started; null for nothing.
     * @param  int  $playwrightExit  What Playwright exits with.
     * @param  bool  $holderStops  Whether the holder says it stopped once the run ends.
     * @param  int  $holderExit  What starting the holder exits with.
     * @param  int  $npmExit  What installing the packages exits with.
     */
    public function __construct(
        private string $checkout,
        private ?StageStatus $whenStarted = null,
        private int $playwrightExit = 0,
        private bool $holderStops = true,
        private int $holderExit = 0,
        private int $npmExit = 0,
    ) {}

    /**
     * Record the run and play the stage's part.
     *
     * @param  list<string>  $command  The program and its arguments.
     * @param  string  $workingDirectory  Where it would run.
     * @param  array<string, string>  $environment  The variables it would get.
     */
    #[\Override]
    public function run(array $command, string $workingDirectory, array $environment = []): int
    {
        $this->commands[] = $command;
        if (in_array('mh:test:stage', $command, true)) {
            $this->whenStarted?->write($this->hostFolder((string) end($command)));

            return $this->holderExit;
        }
        if (in_array('playwright', $command, true)) {
            $folder = $this->hostFolder($this->variable($command, 'MH_E2E_RUN_FOLDER'));
            mkdir($folder.'/report', 0700, true);
            touch($folder.'/report/index.html');
            if ($this->holderStops) {
                (new StageStatus(StageState::Stopped))->write($folder);
            }

            return $this->playwrightExit;
        }
        if (in_array('npm', $command, true)) {
            return $this->npmExit;
        }

        return 0;
    }

    /**
     * Record the capture; it gives nothing back.
     *
     * @param  list<string>  $command  The program and its arguments.
     * @param  string  $workingDirectory  Where it would run.
     */
    #[\Override]
    public function capture(array $command, string $workingDirectory): ProcessOutput
    {
        $this->commands[] = $command;

        return new ProcessOutput(0, '');
    }

    /**
     * Each command as one line, the run's name put as NAME so a test can name what it expects.
     *
     * @return list<string>
     */
    public function commandLines(): array
    {
        return array_map(static fn (array $command): string => (string) preg_replace('/\b[0-9a-f]{12}\b/', 'NAME', implode(' ', $command)), $this->commands);
    }

    /**
     * A run's folder on this machine, from its path in the containers.
     *
     * @param  string  $inContainer  The path as the containers see it.
     */
    private function hostFolder(string $inContainer): string
    {
        return $this->checkout.substr($inContainer, strlen(Workplace::CONTAINER_ROOT));
    }

    /**
     * The value a command passes for a variable with `-e`.
     *
     * @param  list<string>  $command  The command.
     * @param  string  $variableName  The variable.
     */
    private function variable(array $command, string $variableName): string
    {
        foreach ($command as $word) {
            if (str_starts_with($word, $variableName.'=')) {
                return substr($word, strlen($variableName) + 1);
            }
        }

        return '';
    }
}
