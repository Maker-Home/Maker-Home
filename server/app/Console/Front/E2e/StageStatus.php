<?php

declare(strict_types=1);

namespace App\Console\Front\E2e;

/**
 * What a browser stage's holder last said, kept as `stage.json` in the run's folder: the one place the
 * holder, in the server container, tells the front, on the host, how the stage stands.
 *
 * The holder writes it, the front reads it. A write lands whole, by a rename over the old file, so a
 * reader sees the last status or the one before it, never half of one. The addresses are the stage's two
 * servers as the browser names them, set from ready on; the reason says why a stage failed or stopped of
 * its own accord, and is null when it stopped because the run ended.
 */
final readonly class StageStatus
{
    /** The file's name in the run's folder. */
    public const string FILE = 'stage.json';

    /**
     * @param  StageState  $state  Where the stage stands.
     * @param  ?string  $serverUrl  The server's address for the browser, once the stage is ready.
     * @param  ?string  $frontendUrl  The frontend's address for the browser, once the stage is ready.
     * @param  ?string  $reason  Why it failed or stopped by itself; null for none.
     */
    public function __construct(
        public StageState $state,
        public ?string $serverUrl = null,
        public ?string $frontendUrl = null,
        public ?string $reason = null,
    ) {}

    /**
     * The status last written in a run's folder.
     *
     * @param  string  $folder  The run's folder.
     * @return ?self Null when nothing has been written there yet.
     *
     * @throws \UnexpectedValueException When the file holds something that is not a status.
     */
    public static function read(string $folder): ?self
    {
        $text = is_file($folder.'/'.self::FILE) ? @file_get_contents($folder.'/'.self::FILE) : false;
        if ($text === false) {
            return null;
        }
        $fields = json_decode($text, true);
        $state = is_array($fields) && is_string($fields['state'] ?? null) ? StageState::tryFrom($fields['state']) : null;
        if (! is_array($fields) || $state === null) {
            throw new \UnexpectedValueException('The stage status in '.$folder.' is not one the holder writes.');
        }

        return new self(
            $state,
            is_string($fields['serverUrl'] ?? null) ? $fields['serverUrl'] : null,
            is_string($fields['frontendUrl'] ?? null) ? $fields['frontendUrl'] : null,
            is_string($fields['reason'] ?? null) ? $fields['reason'] : null,
        );
    }

    /**
     * The same stage, in another state.
     *
     * @param  StageState  $state  The new state.
     * @param  ?string  $reason  Why, for a stage that failed or stopped by itself.
     */
    public function becoming(StageState $state, ?string $reason = null): self
    {
        return new self($state, $this->serverUrl, $this->frontendUrl, $reason);
    }

    /**
     * Write this status into a run's folder, whole.
     *
     * @param  string  $folder  The run's folder.
     *
     * @throws \RuntimeException When the folder cannot be written, as when the run has been removed.
     */
    public function write(string $folder): void
    {
        $staged = $folder.'/.'.self::FILE.'.'.bin2hex(random_bytes(4));
        $text = json_encode([
            'state' => $this->state->value,
            'serverUrl' => $this->serverUrl,
            'frontendUrl' => $this->frontendUrl,
            'reason' => $this->reason,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT)."\n";
        if (@file_put_contents($staged, $text) === false || ! @rename($staged, $folder.'/'.self::FILE)) {
            @unlink($staged);

            throw new \RuntimeException('The stage status could not be written in '.$folder.'.');
        }
    }
}
