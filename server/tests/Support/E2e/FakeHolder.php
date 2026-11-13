<?php

declare(strict_types=1);

namespace Tests\Support\E2e;

use App\Console\Front\E2e\BrowserStage;
use App\Console\Front\E2e\StageRunFolder;
use App\Console\Front\E2e\StageState;
use App\Console\Front\E2e\StageStatus;

/**
 * A stage's holder that starts nothing, run as a process of its own by {@see StagingProcessRunner} so
 * that it plays its part on the same locks as the real one: it says what a test chose, waits for the
 * front to let the run lock go, and then says it stopped, as the real holder does once the run has
 * ended; and it writes its exit code when it ends, as the shell the front starts the holder under does.
 * It gives up after a time of its own, so a broken front never leaves it running.
 */
final class FakeHolder
{
    /** How long it waits for the run to end before it gives up, in seconds. */
    private const float WAIT_SECONDS = 30.0;

    /** How often it looks at the run lock, in microseconds. */
    private const int LOOK_EVERY = 10_000;

    /**
     * The command that runs one, for proc_open.
     *
     * @param  string  $folder  The run's folder on this machine.
     * @param  ?StageStatus  $whenStarted  What it says first; null for nothing.
     * @param  bool  $stops  Whether it says it stopped once the run ends.
     * @param  ?string  $reason  The reason it gives when it stops; null for none.
     * @param  bool  $opensAnotherRun  Whether, once the run has ended and before it says it stopped, it
     *                                 opens another run beside it, as a second front starting then would.
     * @return list<string>
     */
    public static function command(string $folder, ?StageStatus $whenStarted, bool $stops, ?string $reason, bool $opensAnotherRun): array
    {
        $first = $whenStarted === null ? '' : json_encode([
            'state' => $whenStarted->state->value,
            'serverUrl' => $whenStarted->serverUrl,
            'frontendUrl' => $whenStarted->frontendUrl,
            'reason' => $whenStarted->reason,
        ], JSON_THROW_ON_ERROR);

        return [
            PHP_BINARY, '-r', 'require $argv[1]; exit(Tests\\Support\\E2e\\FakeHolder::main(array_slice($argv, 2)));', '--',
            dirname(__DIR__, 3).'/vendor/autoload.php', $folder, $first, $stops ? '1' : '0', $reason ?? '', $opensAnotherRun ? '1' : '0',
        ];
    }

    /**
     * Play the holder.
     *
     * @param  list<string>  $arguments  As {@see command()} gives them: the folder, the first status as
     *                                   JSON or empty, whether it stops, the reason or empty, and whether
     *                                   it opens another run.
     * @return int Its exit code: 0, or 1 when the run never ended.
     */
    public static function main(array $arguments): int
    {
        [$folder, $first, $stops, $reason, $opensAnotherRun] = $arguments;
        if ($first !== '') {
            /** @var array{state: string, serverUrl: ?string, frontendUrl: ?string, reason: ?string} $fields */
            $fields = json_decode($first, true, flags: JSON_THROW_ON_ERROR);
            (new StageStatus(StageState::from($fields['state']), $fields['serverUrl'], $fields['frontendUrl'], $fields['reason']))->write($folder);
        }
        $deadline = microtime(true) + self::WAIT_SECONDS;
        while (! StageRunFolder::runHasEnded($folder)) {
            if (microtime(true) >= $deadline) {
                return self::end($folder, 1);
            }
            usleep(self::LOOK_EVERY);
        }
        if ($opensAnotherRun === '1') {
            $another = StageRunFolder::open(dirname($folder));
            file_put_contents(dirname($folder, 2).'/anotherRun', $another->name);
        }
        if ($stops === '1') {
            try {
                (new StageStatus(StageState::Stopped, reason: $reason === '' ? null : $reason))->write($folder);
            } catch (\RuntimeException) {
                // The folder was removed under it: what a broken front does, and what a test looks for.
            }
        }

        return self::end($folder, 0);
    }

    /**
     * Write the exit code where the front looks for it, and end with it.
     *
     * @param  string  $folder  The run's folder.
     * @param  int  $exitCode  The exit code.
     */
    private static function end(string $folder, int $exitCode): int
    {
        @file_put_contents($folder.'/'.BrowserStage::HOLDER_EXIT, $exitCode."\n");

        return $exitCode;
    }
}
