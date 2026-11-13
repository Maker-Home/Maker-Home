<?php

declare(strict_types=1);

namespace App\Support\System;

use App\Contracts\SettingsReader;
use App\Enums\System\LogLevel;
use App\Services\System\StoredLog;
use App\Support\Database\DatabaseFailure;
use Monolog\Handler\HandlerInterface;
use Monolog\LogRecord;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The stored log as a destination of the one logger (docs/design.md LOG-4, LOG-7): every line at or
 * above the level the setting gives is also kept in {@see StoredLog}. It sits beside the configured
 * destination, which keeps every line whatever happens here, and always lets a line pass on.
 *
 * Keeping a line must never fail the work that logged it. When the table cannot be written or the
 * setting cannot be read (the database is down, its migration is pending, a unit test has no database),
 * the line is not kept here and the handler stops trying for a minute, so an outage does not cost every
 * line a failed connection; the configured destination still has the line, and one warning there says
 * why the stored log stopped, each time it stops. A line logged while one is being kept is not kept, so
 * a write can never log its way into another, and that warning reaches the configured destination only.
 */
final class StoredLogHandler implements HandlerInterface
{
    /** How long the handler stops trying after a failure, in seconds. */
    private const int PAUSE_SECONDS = 60;

    /** Whether a line is being kept now. */
    private bool $writing = false;

    /** Until when, as a Unix time, nothing is tried; 0 while nothing has failed. */
    private int $pausedUntil = 0;

    /** The settings, once made. */
    private ?SettingsReader $settings = null;

    /** The stored log, once made. */
    private ?StoredLog $log = null;

    /** The one logger, once made. */
    private ?LoggerInterface $logger = null;

    /**
     * The two collaborators that need the keyring and the database are made at the first line, not when
     * the channel is: a process that starts without its master key (`mh config generate-key`) still has
     * its configured channel.
     *
     * @param  \Closure(): SettingsReader  $makeSettings  Makes the settings: the stored log's level.
     * @param  \Closure(): StoredLog  $makeLog  Makes the stored log, where lines are kept.
     * @param  ClockInterface  $clock  The time now, for the pause.
     * @param  \Closure(): LoggerInterface  $makeLogger  Makes the one logger, which says why the stored log stopped.
     */
    public function __construct(
        private readonly \Closure $makeSettings,
        private readonly \Closure $makeLog,
        private readonly ClockInterface $clock,
        private readonly \Closure $makeLogger,
    ) {}

    /**
     * Whether a line is at or above the stored log's level, and the stored log can be tried.
     *
     * @param  LogRecord  $record  The line.
     */
    #[\Override]
    public function isHandling(LogRecord $record): bool
    {
        if ($this->writing || $this->clock->now()->getTimestamp() < $this->pausedUntil) {
            return false;
        }
        try {
            $this->settings ??= ($this->makeSettings)();
            $least = LogLevel::tryFrom($this->settings->text(SystemSettings::STORED_LOG_LEVEL)) ?? LogLevel::from(SystemSettings::DEFAULT_STORED_LOG_LEVEL);
        } catch (\Throwable $failure) {
            $this->pause($failure);

            return false;
        }

        return LogLevel::fromMonolog($record->level)->rank() >= $least->rank();
    }

    /**
     * Keep the line, if it is one to keep. The line always passes on to the next destination.
     *
     * @param  LogRecord  $record  The line.
     */
    #[\Override]
    public function handle(LogRecord $record): bool
    {
        if (! $this->isHandling($record)) {
            return false;
        }
        $this->writing = true;
        try {
            $this->log ??= ($this->makeLog)();
            $this->log->write(LogLine::fromRecord($record));
        } catch (\Throwable $failure) {
            $this->pause($failure);
        } finally {
            $this->writing = false;
        }

        return false;
    }

    /**
     * Keep each line of a batch.
     *
     * @param  list<LogRecord>  $records  The lines.
     */
    #[\Override]
    public function handleBatch(array $records): void
    {
        foreach ($records as $record) {
            $this->handle($record);
        }
    }

    /**
     * Nothing to close: each line is written as it comes.
     */
    #[\Override]
    public function close(): void {}

    /**
     * Stop trying for a while, and say why on the configured destination alone: while the warning is
     * written this handler takes no line. A logger that cannot be made or written leaves only the pause.
     *
     * @param  \Throwable  $cause  What failed.
     */
    private function pause(\Throwable $cause): void
    {
        $this->pausedUntil = $this->clock->now()->getTimestamp() + self::PAUSE_SECONDS;
        $writing = $this->writing;
        $this->writing = true;
        try {
            $this->logger ??= ($this->makeLogger)();
            $this->logger->warning('The stored log stopped keeping lines for '.self::PAUSE_SECONDS.' seconds', [
                'failure' => $cause::class,
                'cause' => DatabaseFailure::describe($cause),
            ]);
        } catch (\Throwable) {
            // The configured destination is the last place a line can go; nothing is left to tell.
        } finally {
            $this->writing = $writing;
        }
    }
}
