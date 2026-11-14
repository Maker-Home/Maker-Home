<?php

declare(strict_types=1);

namespace App\Support\System;

use App\Contracts\SettingsReader;
use App\Contracts\System\Alerts;
use App\Enums\LogContextKey;
use App\Support\Refusal;
use Illuminate\Contracts\Cache\Repository as Cache;
use Monolog\Handler\HandlerInterface;
use Monolog\Level;
use Monolog\LogRecord;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The alert as a destination of the one logger (docs/design.md LOG-5, SLK-6, codingStandards Logging):
 * every line at error or above is also posted, at once, to the place the settings name, beside the
 * configured destination, which keeps every line whatever happens here. It always lets a line pass on.
 *
 * An alert says what the organization calls itself, that an error was logged, what, when, and the request
 * it belongs to, so the line is found in the stored log; never the line's context, which may name a person
 * (SLK-9). What is the line's own message where it is one of the project's own constant lines; where the
 * line reports an exception, it is the exception's class and the file and line it was thrown at, and never
 * the exception's message, which may carry a value it failed on.
 *
 * The repeat guard is shared working state, kept in Laravel's cache, so it holds across requests, workers
 * and scheduler ticks alike: one fault is posted once in each window of the seconds a setting gives
 * ({@see SystemSettings::ALERT_REPEAT_SECONDS}), by whichever process claims it first, and its idempotency
 * key is the fault and its window, so a retry of the same post is the same post. No more than
 * {@see MOST_A_MINUTE} alerts of any faults are posted in one minute. Posting must never fail the work
 * that logged the error: when it cannot post (the transport is off or refuses, the settings or the cache
 * cannot be read), the line is not posted and every process stops trying for a minute, which is said once,
 * at error, while this handler takes no line, so it reaches the system faults queue and alerts nothing.
 * While no place is set nothing is posted; in production that is said once a window, the same way, when
 * an error comes, since an install with no alert place is a fault of its own.
 *
 * Where alerts go, and the guard, are read from the database. So when the database is down nothing is
 * posted, and the health address is what reports it (OPS-4). A line logged while an alert is posted,
 * such as the fault of the transport itself, is not posted, so an alert can never alert its way into
 * another.
 */
final class AlertHandler implements HandlerInterface
{
    /** How long the handler stops trying after a failure, in seconds. */
    public const int PAUSE_SECONDS = 60;

    /** The most alerts posted in one minute, of every fault together. */
    public const int MOST_A_MINUTE = 10;

    /** The most characters of a message an alert carries. */
    private const int MESSAGE_LIMIT = 500;

    /** The cache's name for until when every process stops trying. */
    private const string PAUSED_NAME = 'alert.pausedUntil';

    /** Whether an alert is being posted now. */
    private bool $posting = false;

    /** Until when, as a Unix time, this process tries nothing; 0 while nothing has failed here. */
    private int $pausedUntil = 0;

    /** The settings, once made. */
    private ?SettingsReader $settings = null;

    /** The alerts, once made. */
    private ?Alerts $alerts = null;

    /** The shared working state, once made. */
    private ?Cache $cache = null;

    /** The one logger, once made. */
    private ?LoggerInterface $logger = null;

    /**
     * The collaborators that need the keyring and the database are made at the first error, not when the
     * channel is: a process that starts without its master key still has its configured channel.
     *
     * @param  \Closure(): SettingsReader  $makeSettings  Makes the settings: the organization's name and where alerts go.
     * @param  \Closure(): Alerts  $makeAlerts  Makes what posts the alert.
     * @param  \Closure(): Cache  $makeCache  Makes the shared working state the repeat guard and the pause are kept in.
     * @param  ClockInterface  $clock  The time now.
     * @param  \Closure(): LoggerInterface  $makeLogger  Makes the one logger, which says why alerts stopped.
     * @param  bool  $production  Whether this is a production install, where an unset alert place is a fault.
     * @param  string  $basePath  The server's folder, left off the file an exception names.
     */
    public function __construct(
        private readonly \Closure $makeSettings,
        private readonly \Closure $makeAlerts,
        private readonly \Closure $makeCache,
        private readonly ClockInterface $clock,
        private readonly \Closure $makeLogger,
        private readonly bool $production = false,
        private readonly string $basePath = '',
    ) {}

    /**
     * Whether a line is at error or above, and an alert can be tried.
     *
     * @param  LogRecord  $record  The line.
     */
    #[\Override]
    public function isHandling(LogRecord $record): bool
    {
        return $record->level->value >= Level::Error->value && ! $this->posting && $this->clock->now()->getTimestamp() >= $this->pausedUntil;
    }

    /**
     * Post the line as an alert, if it is one to post. The line always passes on to the next destination.
     *
     * @param  LogRecord  $record  The line.
     */
    #[\Override]
    public function handle(LogRecord $record): bool
    {
        if (! $this->isHandling($record)) {
            return false;
        }
        $now = $this->clock->now()->getTimestamp();
        $what = $this->what($record);
        $fingerprint = hash('sha256', $what);
        $claimed = null;
        $this->posting = true;
        try {
            $settings = $this->settings ??= ($this->makeSettings)();
            $cache = $this->cache ??= ($this->makeCache)();
            $pausedUntil = $cache->get(self::PAUSED_NAME);
            if (is_int($pausedUntil) && $now < $pausedUntil) {
                $this->pausedUntil = $pausedUntil;

                return false;
            }
            $repeat = max(SystemSettings::LEAST_ALERT_REPEAT_SECONDS, $settings->integer(SystemSettings::ALERT_REPEAT_SECONDS));
            $window = intdiv($now, $repeat);
            if (trim($settings->text(SystemSettings::ALERT_TRANSPORT)) === '' || trim($settings->text(SystemSettings::ALERT_PLACE)) === '') {
                if ($this->production && $cache->add('alert.unset.'.$window, true, $repeat)) {
                    $this->say('An error was logged and no alert place is set, so nobody was alerted', ['setting' => SystemSettings::ALERT_PLACE]);
                }

                return false;
            }
            if (! $cache->add('alert.'.$fingerprint.'.'.$window, true, $repeat)) {
                return false;
            }
            $claimed = 'alert.'.$fingerprint.'.'.$window;
            $minute = 'alert.minute.'.intdiv($now, 60);
            $cache->add($minute, 0, 120);
            if ((int) $cache->increment($minute) > self::MOST_A_MINUTE) {
                $cache->forget($claimed);

                return false;
            }
            $this->alerts ??= ($this->makeAlerts)();
            $requestId = $record->extra[LogContextKey::RequestId->value] ?? null;
            $text = $settings->text(SystemSettings::ORGANIZATION_NAME).': an error was logged at '
                .\DateTimeImmutable::createFromInterface($record->datetime)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s').' UTC: '.$what
                .(is_string($requestId) && $requestId !== '' ? ' (request '.$requestId.')' : '');
            $posted = $this->alerts->post($text, 'alert.'.$fingerprint.'.'.$window);
            if ($posted instanceof Refusal) {
                $this->pause('The alert was not posted: '.$posted->devMessage, $claimed);
            }
        } catch (\Throwable $failure) {
            $this->pause('The alert could not be posted: '.$failure::class, $claimed);
        } finally {
            $this->posting = false;
        }

        return false;
    }

    /**
     * Post each line of a batch.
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
     * Nothing to close: each alert is posted as it comes.
     */
    #[\Override]
    public function close(): void {}

    /**
     * What an alert says was logged, on one line: an exception's class and where it was thrown, or else
     * the line's own message.
     *
     * @param  LogRecord  $record  The line.
     */
    private function what(LogRecord $record): string
    {
        $exception = $record->context['exception'] ?? null;
        if ($exception instanceof \Throwable) {
            $file = $exception->getFile();
            if ($this->basePath !== '' && str_starts_with($file, rtrim($this->basePath, '/').'/')) {
                $file = substr($file, strlen(rtrim($this->basePath, '/')) + 1);
            }

            return $exception::class.' thrown at '.$file.':'.$exception->getLine();
        }

        return mb_substr(trim((string) preg_replace('/\s+/', ' ', $record->message)), 0, self::MESSAGE_LIMIT);
    }

    /**
     * Stop trying for a while, in every process where the cache can be written and in this one always,
     * and say why on the configured destination.
     *
     * @param  string  $why  What went wrong, with nothing of the line.
     * @param  ?string  $claimed  The claim of the fault that was not posted, let go so it can be posted after the pause.
     */
    private function pause(string $why, ?string $claimed): void
    {
        $this->pausedUntil = $this->clock->now()->getTimestamp() + self::PAUSE_SECONDS;
        try {
            $this->cache?->put(self::PAUSED_NAME, $this->pausedUntil, self::PAUSE_SECONDS);
            if ($claimed !== null) {
                $this->cache?->forget($claimed);
            }
        } catch (\Throwable) {
            // The pause still holds in this process.
        }
        $this->say('Alerts stopped for '.self::PAUSE_SECONDS.' seconds', ['cause' => $why]);
    }

    /**
     * Say something about alerts at error on the configured destination, while this handler takes no line,
     * so it reaches the system faults queue and is never posted. A logger that cannot be made or written
     * leaves it unsaid.
     *
     * @param  string  $message  What is said.
     * @param  array<string, string>  $context  Its named fields, with nothing of the line.
     */
    private function say(string $message, array $context): void
    {
        $posting = $this->posting;
        $this->posting = true;
        try {
            $this->logger ??= ($this->makeLogger)();
            $this->logger->error($message, $context);
        } catch (\Throwable) {
            // The configured destination is the last place a line can go; nothing is left to tell.
        } finally {
            $this->posting = $posting;
        }
    }
}
