<?php

declare(strict_types=1);

namespace App\Support\System;

use App\Contracts\SettingsReader;
use App\Contracts\System\Alerts;
use App\Enums\LogContextKey;
use App\Support\Integrations\IntegrationSettings;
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
 * file and line it was thrown at, and never the exception's message, which may carry a value it failed on;
 * where a provider wrote the line through the log it is given ({@see PROVIDER_LINE}), it is one constant
 * text, since its message is the provider's and may carry anything. What it is about is the one context
 * field {@see ABOUT}, which a line that many faults share fills with a value that names no person (a
 * provider's name, a job's kind, a migration, an operation's id, a subscription's id), so two such faults
 * are two alerts, each saying which; a provider's line is about that provider.
 *
 * A line logged while the database's default connection is inside a transaction is posted once that
 * transaction has ended: after a failed statement the transaction is aborted, and reading where alerts go
 * would fail on it. The line's facts are taken at once, so the alert says what the line said. The posts
 * that wait are kept here: a process that ends with the transaction still open, a request stopped at its
 * time limit or a job ended at its own, has it rolled back by the step the system part adds to
 * {@see ShutdownSteps}, so they are posted then, and {@see shutDown()} counts as left out any that still
 * wait.
 *
 * The repeat guard is shared working state, kept in Laravel's cache, so it holds across requests, workers
 * and scheduler ticks alike: one fault is posted once in the seconds a setting gives
 * ({@see SystemSettings::ALERT_REPEAT_SECONDS}), counted from the moment it was first posted, by whichever
 * process claims it first. The span's start is kept beside the claim, and the idempotency key is the
 * fault and that start, so a retry of the same post is the same post. A claim is taken for a little longer
 * than one call to a provider may take ({@see IntegrationSettings::CALL_SECONDS}) and lengthened to the
 * span's end only once the post is taken, so a process that dies while it posts holds the fault back for
 * moments, not for the span; one that ends in the post lets its claim go at {@see shutDown()}. Each fault
 * keeps two entries, and the minute's count is one entry that holds its minute of the clock, so the cache
 * keeps a few entries for each fault and a few more. No more than {@see MOST_A_MINUTE} alerts of any faults
 * are posted in one minute of the clock, so at the turn of a minute up to twice that can go within
 * seconds; the first error past it posts one more line, which says more are being logged and points to
 * the system faults queue.
 *
 * Posting must never fail the work that logged the error. When the transport refuses, every process
 * stops trying for a minute; when the settings, the cache or the transport cannot be read, this process
 * alone does. Either is said once, at error, while this handler takes no line, so it reaches the system
 * faults queue and alerts nothing. Every error that is not posted, by the cap, a pause or a failed post,
 * is counted in the cache, and once posts go again one line says how many errors were left out and points
 * to the system faults queue: it is posted before the next alert, or by the scheduler's minute
 * ({@see postMissed()}), whichever comes first, by one process at a time. While the cache cannot be
 * reached the count is kept in this process and added to the cache's at its next line that reaches it,
 * which a worker and the scheduler live to see; a web process that ends first loses it. While no place is
 * set nothing is posted; in production that is said once a span, the same way, when an error comes, since
 * an install with no alert place is a fault of its own.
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

    /**
     * The context field that says a provider wrote the line, through the log it is given, with the
     * provider's name: the line is then alerted by a constant text about that provider.
     */
    public const string PROVIDER_LINE = 'loggedByProvider';

    /** What an alert says was logged, for a line a provider wrote. */
    public const string PROVIDER_LINE_TEXT = 'A provider logged an error';

    /** The seconds a claim outlasts one call to a provider, before its post is taken. */
    public const int CLAIM_MARGIN_SECONDS = 15;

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

    /** The cache's name for the claim of the process that says the count of errors left out. */
    private const string SAYING_MISSED_NAME = 'alert.sayingMissed';

    /** The start of the cache's name for when a fault's span began. */
    private const string SPAN_NAME = 'alert.since.';

    /** How long the count of errors left out is kept while nothing can be posted, in seconds: a day. */
    private const int MISSED_KEPT_SECONDS = 86400;

    /** Whether an alert is being posted now. */
    private bool $posting = false;

    /** The claim this process holds while it posts a fault; null while it holds none. */
    private ?string $claimed = null;

    /** Whether this process holds the claim to say the count of errors left out. */
    private bool $sayingMissed = false;

    /** Errors left out while the cache could not be reached, not yet added to its count. */
    private int $missedHere = 0;

    /** @var array<int, true> The posts that wait for the default connection's transaction, by number. */
    private array $waiting = [];

    /** The number the next post that waits is kept by. */
    private int $nextWaiting = 0;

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
        if ($this->afterTransactions === null) {
            $this->post($what, $about, $at, $requestId);

            return false;
        }
        $number = $this->nextWaiting++;
        $this->waiting[$number] = true;
        $post = function () use ($number, $what, $about, $at, $requestId): void {
            if (isset($this->waiting[$number])) {
                unset($this->waiting[$number]);
                $this->post($what, $about, $at, $requestId);
            }
        };
        try {
            ($this->afterTransactions)($post);
        } catch (\Throwable $failure) {
            unset($this->waiting[$number]);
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
     * What is left when the process ends (the system part's step in {@see ShutdownSteps}, after the
     * transaction is rolled back): a claim held by a post the process was stopped in is let go, and that
     * error, with every post still waiting for a transaction, is counted as left out.
     */
    public function shutDown(): void
    {
        $missed = count($this->waiting);
        $this->waiting = [];
        if ($this->claimed !== null) {
            $missed++;
            try {
                $this->cache?->forget($this->claimed);
            } catch (\Throwable) {
                // The claim lapses by its own short time.
            }
            $this->claimed = null;
        }
        if ($this->sayingMissed) {
            try {
                $this->cache?->forget(self::SAYING_MISSED_NAME);
            } catch (\Throwable) {
                // The claim lapses by its own short time.
            }
            $this->sayingMissed = false;
        }
        $this->posting = false;
        for (; $missed > 0; $missed--) {
            $this->countMissed();
        }
    }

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
            $this->addMissedHere($cache);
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
        $this->posting = true;
        try {
            $settings = $this->settings ??= ($this->makeSettings)();
            $cache = $this->cache ??= ($this->makeCache)();
            $this->addMissedHere($cache);
            if ($this->pausedHere($cache)) {
                $this->countMissedIn($cache);

                return;
            }
            $repeat = min(SystemSettings::MOST_ALERT_REPEAT_SECONDS, max(SystemSettings::LEAST_ALERT_REPEAT_SECONDS, $settings->integer(SystemSettings::ALERT_REPEAT_SECONDS)));
            if (! $this->placeIsSet($settings)) {
                if ($this->production && $cache->add(self::UNSET_NAME, true, $repeat)) {
                    $this->say('An error was logged and no alert place is set, so nobody was alerted', ['setting' => SystemSettings::ALERT_PLACE]);
                }

                return;
            }
            $start = $this->spanStart($cache, $fingerprint, $now, $repeat);
            $claim = 'alert.'.$fingerprint;
            if (! $cache->add($claim, $start, min(max(1, $start + $repeat - $now), $this->claimSeconds($settings)))) {
                return;
            }
            $this->claimed = $claim;
            $minuteLeft = max(1, 60 - $now % 60);
            $cache->add(self::MINUTE_NAME, 0, $minuteLeft);
            if ((int) $cache->increment(self::MINUTE_NAME) > self::MOST_A_MINUTE) {
                $cache->forget($claim);
                $this->claimed = null;
                $this->countMissedIn($cache);
                if ($cache->add(self::OVER_CAP_NAME, true, $minuteLeft)) {
                    $this->send($settings->text(SystemSettings::ORGANIZATION_NAME).': more errors are being logged than are alerted; the system faults queue has every one.', 'alert.overCap.'.intdiv($now, 60), null);
                }

                return;
            }
            if (! $this->sayMissed($settings, $cache)) {
                $cache->forget($claim);
                $this->claimed = null;
                $this->countMissedIn($cache);

                return;
            }
            $text = $settings->text(SystemSettings::ORGANIZATION_NAME).': an error was logged at '.$at.' UTC: '.$what
                .($about !== '' ? ' (about '.$about.')' : '')
                .($requestId !== null ? ' (request '.$requestId.')' : '');
            if ($this->send($text, 'alert.'.$fingerprint.'.'.$start, $claim)) {
                $cache->put($claim, $start, max(1, $start + $repeat - $this->clock->now()->getTimestamp()));
            } else {
                $this->countMissedIn($cache);
            }
            $this->claimed = null;
        } catch (\Throwable $failure) {
            $claimed = $this->claimed;
            $this->claimed = null;
            $this->pause('The alert could not be posted: '.$failure::class, false, $claimed);
            $this->countMissed();
        } finally {
            $this->posting = false;
        }
    }

    /**
     * When the span of one fault began: now, for a fault not posted in the last span, or else the moment
     * the span was first claimed, which a retry of a refused post keeps.
     *
     * @param  Cache  $cache  The shared working state.
     * @param  string  $fingerprint  The fault.
     * @param  int  $now  Now, as a Unix time.
     * @param  int  $repeat  The seconds of a span.
     * @return int The start, as a Unix time.
     */
    private function spanStart(Cache $cache, string $fingerprint, int $now, int $repeat): int
    {
        $cache->add(self::SPAN_NAME.$fingerprint, $now, $repeat);
        $start = $cache->get(self::SPAN_NAME.$fingerprint);

        return is_int($start) && $start <= $now && $start > $now - $repeat ? $start : $now;
    }

    /**
     * How long a claim is first taken for: a little longer than one call to the transport may take.
     *
     * @param  SettingsReader  $settings  The provider call's limit.
     */
    private function claimSeconds(SettingsReader $settings): int
    {
        return max(1, $settings->integer(IntegrationSettings::CALL_SECONDS)) + self::CLAIM_MARGIN_SECONDS;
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
     * Post how many errors were left out, when any were, and take them off the count once it is posted:
     * by one process at a time, which claims the saying first, so two never say one count and take it off
     * twice. Another process saying it now is left to it.
     *
     * @param  SettingsReader  $settings  The organization's name.
     * @param  Cache  $cache  The count.
     * @return bool False when the post was refused, and every process now waits.
     */
    private function sayMissed(SettingsReader $settings, Cache $cache): bool
    {
        $missed = $cache->get(self::MISSED_NAME);
        if (! is_int($missed) || $missed < 1 || ! $cache->add(self::SAYING_MISSED_NAME, true, $this->claimSeconds($settings))) {
            return true;
        }
        $this->sayingMissed = true;
        try {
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
        } finally {
            $cache->forget(self::SAYING_MISSED_NAME);
            $this->sayingMissed = false;
        }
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
     * Count an error left out, in the shared count where the cache can be reached, and in this process
     * where it cannot, until a later line reaches it.
     */
    private function countMissed(): void
    {
        try {
            $this->cache ??= ($this->makeCache)();
            $this->countMissedIn($this->cache);
        } catch (\Throwable) {
            $this->missedHere++;
        }
    }

    /**
     * Add the errors this process left out while the cache could not be reached to the shared count.
     *
     * @param  Cache  $cache  The shared working state, which answers now.
     */
    private function addMissedHere(Cache $cache): void
    {
        if ($this->missedHere < 1) {
            return;
        }
        $cache->add(self::MISSED_NAME, 0, self::MISSED_KEPT_SECONDS);
        $cache->increment(self::MISSED_NAME, $this->missedHere);
        $this->missedHere = 0;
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
     * What an alert says was logged, on one line: a constant text for a provider's line, an exception's
     * class and where it was thrown, or else the line's own message.
     *
     * @param  LogRecord  $record  The line.
     */
    private function what(LogRecord $record): string
    {
        if (is_string($record->context[self::PROVIDER_LINE] ?? null)) {
            return self::PROVIDER_LINE_TEXT;
        }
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
     * What a line says it is about, on one line: the provider that wrote it, or else its {@see ABOUT};
     * empty when it names nothing.
     *
     * @param  LogRecord  $record  The line.
     */
    private function about(LogRecord $record): string
    {
        $provider = $record->context[self::PROVIDER_LINE] ?? null;
        $about = is_string($provider) ? 'provider '.$provider : $record->context[self::ABOUT] ?? null;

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
