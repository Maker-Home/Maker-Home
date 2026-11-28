<?php

declare(strict_types=1);

namespace Tests\Support\E2e;

use App\Console\Front\E2e\BrowserStage;
use App\Console\Front\E2e\ProcessStarter;
use App\Console\Front\E2e\StageStatus;
use App\Console\Front\ProcessOutput;
use App\Console\Front\ProcessRunner;
use App\Console\Front\Workplace;

/**
 * A process runner that starts no container and plays the stage's part: it records every program it was
 * asked to run. Asked to start the stage's holder, it starts a {@see FakeHolder} on the run's folder, a
 * process of its own on the same locks as the real holder, which says what the test chose and says it
 * stopped once the front lets the run lock go; or, for a holder that ends before its time, writes what
 * the holder wrote and its exit code, as the shell the front starts it under would. Asked to start
 * Playwright, it writes a report into the run's folder and answers the exit code chosen.
 */
final class StagingProcessRunner implements ProcessRunner, ProcessStarter
{
    /** @var list<list<string>> */
    private array $commands = [];

    /** @var list<resource> The fake holders started. */
    private array $holders = [];

    /** @var ?\Closure(): void What a test does while Playwright would be running. */
    private ?\Closure $whilePlaywright = null;

    /**
     * @param  string  $checkout  The checkout's root on this machine.
     * @param  ?StageStatus  $whenStarted  What the holder says once started; null for nothing.
     * @param  int  $playwrightExit  What Playwright exits with.
     * @param  bool  $holderStops  Whether the holder says it stopped once the run ends.
     * @param  int  $holderExit  What starting the holder exits with.
     * @param  int  $npmExit  What installing the packages exits with.
     * @param  ?string  $stopReason  The reason the holder gives when it stops; null for none.
     * @param  bool  $holderOpensAnotherRun  Whether the holder opens a second run as the first ends.
     * @param  ?string  $holderEndsSaying  What a holder that ends at once, before any status, wrote; null
     *                                     for a holder that runs.
     * @param  bool  $playwrightContainerFound  Whether docker finds the run's Playwright container.
     */
    public function __construct(
        private string $checkout,
        private ?StageStatus $whenStarted = null,
        private int $playwrightExit = 0,
        private bool $holderStops = true,
        private int $holderExit = 0,
        private int $npmExit = 0,
        private ?string $stopReason = null,
        private bool $holderOpensAnotherRun = false,
        private ?string $holderEndsSaying = null,
        private bool $playwrightContainerFound = false,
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
        if (in_array('sh', $command, true) && str_contains(implode(' ', $command), 'mh:test:stage')) {
            if ($this->holderExit === 0) {
                $this->startHolder($this->hostFolder((string) end($command)));
            }

            return $this->holderExit;
        }
        if (in_array('npm', $command, true)) {
            return $this->npmExit;
        }

        return 0;
    }

    /**
     * Record Playwright's start, write its report into the run's folder, and answer that it has ended.
     *
     * @param  list<string>  $command  The program and its arguments.
     * @param  string  $workingDirectory  Where it would run.
     * @return \Closure(): ?int
     */
    #[\Override]
    public function start(array $command, string $workingDirectory): \Closure
    {
        $this->commands[] = $command;
        $folder = $this->hostFolder($this->variable($command, 'MH_E2E_RUN_FOLDER'));
        mkdir($folder.'/report', 0700, true);
        touch($folder.'/report/index.html');
        if ($this->whilePlaywright !== null) {
            ($this->whilePlaywright)();
        }
        $exitCode = $this->playwrightExit;

        return static fn (): int => $exitCode;
    }

    /**
     * Do something while Playwright would be running.
     *
     * @param  \Closure(): void  $then  What to do.
     */
    public function onPlaywright(\Closure $then): void
    {
        $this->whilePlaywright = $then;
    }

    /**
     * Wait for every fake holder started to end.
     */
    public function awaitHolders(): void
    {
        foreach ($this->holders as $holder) {
            proc_close($holder);
        }
        $this->holders = [];
    }

    /**
     * Record the capture. Docker's listing of containers finds the run's Playwright container when the
     * test says it is there; anything else gives nothing back.
     *
     * @param  list<string>  $command  The program and its arguments.
     * @param  string  $workingDirectory  Where it would run.
     */
    #[\Override]
    public function capture(array $command, string $workingDirectory): ProcessOutput
    {
        $this->commands[] = $command;
        $listing = in_array('ps', $command, true);

        return new ProcessOutput(0, $listing && $this->playwrightContainerFound ? "0123456789ab\n" : '');
    }

    /**
     * Record each program, as a capture is recorded, and hand each on with nothing written: the browser
     * stage runs nothing beside anything else.
     *
     * @param  list<array{command: list<string>, workingDirectory: string, environment: array<string, string>}>  $programs  The programs.
     * @param  int  $atOnce  The most that would run at one time.
     * @param  \Closure(int, ProcessOutput, float): void  $finished  Given each program's place, what it gave, and the seconds it ran.
     */
    #[\Override]
    public function captureEach(array $programs, int $atOnce, \Closure $finished): void
    {
        foreach ($programs as $place => $program) {
            $finished($place, $this->capture($program['command'], $program['workingDirectory']), 0.0);
        }
    }

    /**
     * Play the holder in a run's folder: a fake holder process, or one that has already ended.
     *
     * @param  string  $folder  The run's folder on this machine.
     */
    private function startHolder(string $folder): void
    {
        if ($this->holderEndsSaying !== null) {
            file_put_contents($folder.'/'.BrowserStage::HOLDER_OUTPUT, $this->holderEndsSaying);
            file_put_contents($folder.'/'.BrowserStage::HOLDER_EXIT, "1\n");

            return;
        }
        $holder = proc_open(
            FakeHolder::command($folder, $this->whenStarted, $this->holderStops, $this->stopReason, $this->holderOpensAnotherRun),
            [0 => ['file', '/dev/null', 'r'], 1 => ['file', '/dev/null', 'w'], 2 => ['file', dirname($folder, 2).'/fakeHolder.err', 'a']],
            $pipes,
        );
        if ($holder === false) {
            throw new \RuntimeException('The fake holder could not be started.');
        }
        $this->holders[] = $holder;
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
