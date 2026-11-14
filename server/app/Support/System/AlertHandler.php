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
 * every line at error or above is also posted to the place the settings name, beside the configured
 * destination, which keeps every line whatever happens here. It always lets a line pass on.
 *
 * An alert says what the organization calls itself, that an error was logged, what, when, what it is
 * about, and the request it belongs to, so the line is found in the stored log; never the rest of the
 * line's context, which may name a person (SLK-9). What is the line's own message where it is one of the
 * project's own constant lines; where the line reports an exception, it is the exception's class and the
 * file and line it was thrown at, and never the exception's message, which may carry a value it failed on.
 * What it is about is the one context field {@see ABOUT}, which a line that many faults share fills with a
 * value that names no person (a provider's name, a job's key, a notification's key and a hook's id), so two
 * such faults are two alerts, each saying which.
 *
 * A line logged while the database's default connection is inside a transaction is posted once that
 * transaction has ended: after a failed statement the transaction is aborted, and reading where alerts go
 * would fail on it. The line's facts are taken at once, so the alert says what the line said.
 *
 * The repeat guard is shared working state, kept in Laravel's cache, so it holds across requests, workers
 * and scheduler ticks alike: one fault is posted once in each window of the seconds a setting gives
 * ({@see SystemSettings::ALERT_REPEAT_SECONDS}), by whichever process claims it first, and its idempotency
 * key is the fault and its window, so a retry of the same post is the same post. Each fault keeps one entry
 * that holds its window, and the minute's count is one entry that holds its minute, so the cache keeps an
 * entry for each fault and a few more, and never one a window. No more than {@see MOST_A_MINUTE} alerts of
 * any faults are posted in one minute; the first error past it posts one more line, which says more are
 * being logged and points to the system faults queue.
 *
 * Posting must never fail the work that logged the error. When the transport refuses, every process
 * stops trying for a minute; when the settings, the cache or the transport cannot be read, this process
 * alone does. Either is said once, at error, while this handler takes no line, so it reaches the system
 * faults queue and alerts nothing. Every error that is not posted, by the cap, a pause or a failed post,
 * is counted in the cache, and once posts go again one line says how many errors were left out and points
 * to the system faults queue: it is posted before the next alert, or by the scheduler's minute
 * ({@see postMissed()}), whichever comes first. While no place is set nothing is posted; in production
 * that is said once a window, the same way, when an error comes, since an install with no alert place is
 * a fault of its own.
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

    /** The context field a line names what it is about by, when many faults share its message. */
    public const string ABOUT = 'about';

    /** The most characters of a message an alert carries. */
    private const int MESSAGE_LIMIT = 500;

    /** The most characters of what a line is about that an alert carries. */
    private const int ABOUT_LIMIT = 200;

    /** The cache's name for until when every process stops trying. */
    private const string PAUSED_NAME = 'alert.pausedUntil';

    /** The cache's name for the count of this minute's alerts, which holds its minute. */
    private const string MINUTE_NAME = 'alert.minute';

    /** The cache's name for the mark that this minute's cap was passed and said. */
    private const string OVER_CAP_NAME = 'alert.overCap';

    /** The cache's name for the mark that the unset place was said in this window. */
    private const string UNSET_NAME = 'alert.unset';

    /** The cache's name for how many errors were left out and not yet said. */
    private const string MISSED_NAME = 'alert.missed';

    /** How long the count of errors left out is kept while nothing can be posted, in seconds: a day. */
    private const int MISSED_KEPT_SECONDS = 86400;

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
     * @param  ?\Closure(\Closure(): void): void  $afterTransactions  Runs a post now, or once the default
     *                                                                connection's transaction has ended; null runs it now.
     */
    public function __construct(
        private readonly \Closure $makeSettings,
        private readonly \Closure $makeAlerts,
        private readonly \Closure $makeCache,
        private readonly ClockInterface $clock,
        private readonly \Closure $makeLogger,
        private readonly bool $production = false,
        private readonly string $basePath = '',
        private readonly ?\Closure $afterTransactions = null,
    ) {}

    /**
     * Whether a line is at error or above and no alert is being posted: one logged in a pause is taken, to
     * be counted as left out.
     *
     * @param  LogRecord  $record  The line.
     */
    #[\Override]
    public function isHandling(LogRecord $record): bool
    {
        return $record->level->value >= Level::Error->value && ! $this->posting;
    }

    /**
     * Post the line as an alert, if it is one to post, now or once the request's transaction has ended.
     * The line always passes on to the next destination.
     *
     * @param  LogRecord  $record  The line.
     */
    #[\Override]
    public function handle(LogRecord $record): bool
    {
        if ($record->level->value < Level::Error->value || $this->posting) {
            return false;
        }
        if ($this->clock->now()->getTimestamp() < $this->pausedUntil) {
            $this->countMissed();

            return false;
        }
        $what = $this->what($record);
        $about = $this->about($record);
        $at = \DateTimeImmutable::createFromInterface($record->datetime)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s');
        $requestId = $record->extra[LogContextKey::RequestId->value] ?? null;
        $requestId = is_string($requestId) && $requestId !== '' ? $requestId : null;
        $post = function () use ($what, $about, $at, $requestId): void {
            $this->post($what, $about, $at, $requestId);
        };
        if ($this->afterTransactions === null) {
            $post();

            return false;
        }
        try {
            ($this->afterTransactions)($post);
        } catch (\Throwable $failure) {
            $this->pause('The alert could not wait for the transaction: '.$failure::class, false);
            $this->countMissed();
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
     * Post the line that says how many errors were left out, when any were and posts go again: the
     * scheduler's minute calls this, so a fault that happened once in a pause is still said.
     */
    public function postMissed(): void
    {
        if ($this->posting || $this->clock->now()->getTimestamp() < $this->pausedUntil) {
            return;
        }
        $this->posting = true;
        try {
            $settings = $this->settings ??= ($this->makeSettings)();
            $cache = $this->cache ??= ($this->makeCache)();
            if (! $this->pausedHere($cache) && $this->placeIsSet($settings)) {
                $this->sayMissed($settings, $cache);
            }
        } catch (\Throwable $failure) {
            $this->pause('The alert could not be posted: '.$failure::class, false);
        } finally {
            $this->posting = false;
        }
    }

    /**
     * Post one fault, if the guard lets it.
     *
     * @param  string  $what  What was logged, on one line.
     * @param  string  $about  What it is about; empty for nothing named.
     * @param  string  $at  When it was logged, in UTC.
     * @param  ?string  $requestId  The request it belongs to.
     */
    private function post(string $what, string $about, string $at, ?string $requestId): void
    {
        $now = $this->clock->now()->getTimestamp();
        $fingerprint = hash('sha256', $what."\n".$about);
        $claimed = null;
        $this->posting = true;
        try {
            $settings = $this->settings ??= ($this->makeSettings)();
            $cache = $this->cache ??= ($this->makeCache)();
            if ($this->pausedHere($cache)) {
                $this->countMissedIn($cache);

                return;
            }
            $repeat = min(SystemSettings::MOST_ALERT_REPEAT_SECONDS, max(SystemSettings::LEAST_ALERT_REPEAT_SECONDS, $settings->integer(SystemSettings::ALERT_REPEAT_SECONDS)));
            $window = intdiv($now, $repeat);
            $windowLeft = max(1, ($window + 1) * $repeat - $now);
            if (! $this->placeIsSet($settings)) {
                if ($this->production && $cache->add(self::UNSET_NAME, $window, $windowLeft)) {
                    $this->say('An error was logged and no alert place is set, so nobody was alerted', ['setting' => SystemSettings::ALERT_PLACE]);
                }

                return;
            }
            $claim = 'alert.'.$fingerprint;
            if (! $cache->add($claim, $window, $windowLeft)) {
                return;
            }
            $claimed = $claim;
            $minuteLeft = max(1, 60 - $now % 60);
            $cache->add(self::MINUTE_NAME, 0, $minuteLeft);
            if ((int) $cache->increment(self::MINUTE_NAME) > self::MOST_A_MINUTE) {
                $cache->forget($claimed);
                $claimed = null;
                $this->countMissedIn($cache);
                if ($cache->add(self::OVER_CAP_NAME, true, $minuteLeft)) {
                    $this->send($settings->text(SystemSettings::ORGANIZATION_NAME).': more errors are being logged than are alerted; the system faults queue has every one.', 'alert.overCap.'.intdiv($now, 60), null);
                }

                return;
            }
            if (! $this->sayMissed($settings, $cache)) {
                $cache->forget($claimed);
                $claimed = null;
                $this->countMissedIn($cache);

                return;
            }
            $text = $settings->text(SystemSettings::ORGANIZATION_NAME).': an error was logged at '.$at.' UTC: '.$what
                .($about !== '' ? ' (about '.$about.')' : '')
                .($requestId !== null ? ' (request '.$requestId.')' : '');
            $sent = $this->send($text, 'alert.'.$fingerprint.'.'.$window, $claimed);
            $claimed = null;
            if (! $sent) {
                $this->countMissedIn($cache);
            }
        } catch (\Throwable $failure) {
            $this->pause('The alert could not be posted: '.$failure::class, false, $claimed);
            $this->countMissed();
        } finally {
            $this->posting = false;
        }
    }

    /**
     * Post one line; a refusal pauses every process.
     *
     * @param  string  $text  The line.
     * @param  string  $idempotencyKey  What the transport is given.
     * @param  ?string  $claimed  The claim to let go when it is refused, so it can be posted after the pause.
     * @return bool Whether it was posted.
     */
    private function send(string $text, string $idempotencyKey, ?string $claimed): bool
    {
        $this->alerts ??= ($this->makeAlerts)();
        $posted = $this->alerts->post($text, $idempotencyKey);
        if ($posted instanceof Refusal) {
            $this->pause('The alert was not posted: '.$posted->devMessage, true, $claimed);

            return false;
        }

        return true;
    }

    /**
     * Post how many errors were left out, when any were, and take them off the count once it is posted.
     *
     * @param  SettingsReader  $settings  The organization's name.
     * @param  Cache  $cache  The count.
     * @return bool False when the post was refused, and every process now waits.
     */
    private function sayMissed(SettingsReader $settings, Cache $cache): bool
    {
        $missed = $cache->get(self::MISSED_NAME);
        if (! is_int($missed) || $missed < 1) {
            return true;
        }
        $now = $this->clock->now()->getTimestamp();
        $text = $settings->text(SystemSettings::ORGANIZATION_NAME).': '.$missed.' '.($missed === 1 ? 'error was' : 'errors were').' logged and not alerted; the system faults queue has every one.';
        if (! $this->send($text, 'alert.missed.'.$now, null)) {
            return false;
        }
        $cache->decrement(self::MISSED_NAME, $missed);

        return true;
    }

    /**
     * Whether every process is stopped now, as the shared pause says; this process then stops too.
     *
     * @param  Cache  $cache  The shared working state.
     */
    private function pausedHere(Cache $cache): bool
    {
        $pausedUntil = $cache->get(self::PAUSED_NAME);
        if (is_int($pausedUntil) && $this->clock->now()->getTimestamp() < $pausedUntil) {
            $this->pausedUntil = $pausedUntil;

            return true;
        }

        return false;
    }

    /**
     * Whether a transport and a place are set for alerts.
     *
     * @param  SettingsReader  $settings  The settings.
     */
    private function placeIsSet(SettingsReader $settings): bool
    {
        return trim($settings->text(SystemSettings::ALERT_TRANSPORT)) !== '' && trim($settings->text(SystemSettings::ALERT_PLACE)) !== '';
    }

    /**
     * Count an error left out, in the shared count, where the cache can be reached.
     */
    private function countMissed(): void
    {
        try {
            $this->cache ??= ($this->makeCache)();
            $this->countMissedIn($this->cache);
        } catch (\Throwable) {
            // The line is still on the configured destination and in the system faults queue.
        }
    }

    /**
     * Count an error left out.
     *
     * @param  Cache  $cache  The shared working state.
     */
    private function countMissedIn(Cache $cache): void
    {
        $cache->add(self::MISSED_NAME, 0, self::MISSED_KEPT_SECONDS);
        $cache->increment(self::MISSED_NAME);
    }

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
     * What a line says it is about, on one line; empty when it names nothing.
     *
     * @param  LogRecord  $record  The line.
     */
    private function about(LogRecord $record): string
    {
        $about = $record->context[self::ABOUT] ?? null;

        return is_string($about) ? mb_substr(trim((string) preg_replace('/\s+/', ' ', $about)), 0, self::ABOUT_LIMIT) : '';
    }

    /**
     * Stop trying for a while, in this process always and, for a transport's refusal, in every process
     * where the cache can be written, and say why on the configured destination.
     *
     * @param  string  $why  What went wrong, with nothing of the line.
     * @param  bool  $shared  Whether every process stops: only for a transport's refusal, so a fault of
     *                        this process alone, such as a read that failed, stops nobody else.
     * @param  ?string  $claimed  The claim of the fault that was not posted, let go so it can be posted after the pause.
     */
    private function pause(string $why, bool $shared, ?string $claimed = null): void
    {
        $this->pausedUntil = $this->clock->now()->getTimestamp() + self::PAUSE_SECONDS;
        try {
            if ($shared) {
                $this->cache?->put(self::PAUSED_NAME, $this->pausedUntil, self::PAUSE_SECONDS);
            }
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
