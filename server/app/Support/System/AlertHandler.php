<?php

declare(strict_types=1);

namespace App\Support\System;

use App\Contracts\SettingsReader;
use App\Contracts\System\Alerts;
use App\Enums\LogContextKey;
use App\Support\Refusal;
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
 * An alert says what the organization calls itself, that an error was logged, the line's message, when,
 * and the request it belongs to, so the line is found in the stored log; never the line's context, which
 * may name a person (SLK-9). A message repeated within a quarter of an hour in one process is posted once,
 * so a storm of one error is one alert. Posting must never fail the work that logged the error: when it
 * cannot post (the transport is off or refuses, the settings cannot be read), the line is not posted and
 * the handler stops trying for a minute, saying why once on the configured destination. While no place
 * is set, nothing is posted and nothing is said. A line logged while an alert is posted, such as the fault of
 * the transport itself, is not posted, so an alert can never alert its way into another.
 */
final class AlertHandler implements HandlerInterface
{
    /** How long one message is not posted again, in seconds. */
    public const int REPEAT_SECONDS = 900;

    /** How long the handler stops trying after a failure, in seconds. */
    private const int PAUSE_SECONDS = 60;

    /** The most characters of a message an alert carries. */
    private const int MESSAGE_LIMIT = 500;

    /** Whether an alert is being posted now. */
    private bool $posting = false;

    /** Until when, as a Unix time, nothing is tried; 0 while nothing has failed. */
    private int $pausedUntil = 0;

    /** @var array<string, int> When each message was last posted, as a Unix time, by its fingerprint. */
    private array $postedAt = [];

    /** The settings, once made. */
    private ?SettingsReader $settings = null;

    /** The alerts, once made. */
    private ?Alerts $alerts = null;

    /** The one logger, once made. */
    private ?LoggerInterface $logger = null;

    /**
     * The collaborators that need the keyring and the database are made at the first error, not when the
     * channel is: a process that starts without its master key still has its configured channel.
     *
     * @param  \Closure(): SettingsReader  $makeSettings  Makes the settings: the organization's name and where alerts go.
     * @param  \Closure(): Alerts  $makeAlerts  Makes what posts the alert.
     * @param  ClockInterface  $clock  The time now.
     * @param  \Closure(): LoggerInterface  $makeLogger  Makes the one logger, which says why alerts stopped.
     */
    public function __construct(
        private readonly \Closure $makeSettings,
        private readonly \Closure $makeAlerts,
        private readonly ClockInterface $clock,
        private readonly \Closure $makeLogger,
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
        $message = mb_substr(trim((string) preg_replace('/\s+/', ' ', $record->message)), 0, self::MESSAGE_LIMIT);
        $fingerprint = hash('sha256', $message);
        if ($now - ($this->postedAt[$fingerprint] ?? PHP_INT_MIN) < self::REPEAT_SECONDS) {
            return false;
        }
        $this->posting = true;
        try {
            $settings = $this->settings ??= ($this->makeSettings)();
            if (trim($settings->text(SystemSettings::ALERT_TRANSPORT)) === '' || trim($settings->text(SystemSettings::ALERT_PLACE)) === '') {
                return false;
            }
            $this->alerts ??= ($this->makeAlerts)();
            $requestId = $record->extra[LogContextKey::RequestId->value] ?? null;
            $text = $settings->text(SystemSettings::ORGANIZATION_NAME).': an error was logged at '
                .\DateTimeImmutable::createFromInterface($record->datetime)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s').' UTC: '.$message
                .(is_string($requestId) && $requestId !== '' ? ' (request '.$requestId.')' : '');
            $posted = $this->alerts->post($text, 'alert.'.$fingerprint.'.'.$now);
            if ($posted instanceof Refusal) {
                $this->pause('The alert was not posted: '.$posted->devMessage);
            } else {
                $this->postedAt[$fingerprint] = $now;
            }
        } catch (\Throwable $failure) {
            $this->pause('The alert could not be posted: '.$failure::class);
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
     * Stop trying for a while, and say why on the configured destination: while the warning is written
     * this handler takes no line. A logger that cannot be made or written leaves only the pause.
     *
     * @param  string  $why  What went wrong, with nothing of the line.
     */
    private function pause(string $why): void
    {
        $this->pausedUntil = $this->clock->now()->getTimestamp() + self::PAUSE_SECONDS;
        try {
            $this->logger ??= ($this->makeLogger)();
            $this->logger->warning('Alerts stopped for '.self::PAUSE_SECONDS.' seconds', ['cause' => $why]);
        } catch (\Throwable) {
            // The configured destination is the last place a line can go; nothing is left to tell.
        }
    }
}
