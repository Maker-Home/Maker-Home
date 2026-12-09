<?php

declare(strict_types=1);

namespace App\Services\FirstParty;

use App\Contracts\SettingsReader;
use App\Enums\RateLimits\SecurityEventType;
use App\Services\RateLimits\RateLimitCounts;
use App\Services\RateLimits\SecurityEvents;
use App\Support\Api\RefusalResponse;
use App\Support\Api\StandardRefusals;
use App\Support\FirstParty\FirstPartySettings;
use App\Support\PublicId;
use Illuminate\Cache\RateLimiter;
use Psr\Log\LoggerInterface;

/**
 * The browsers one frontend's key may open in a minute (docs/design.md SEC-7, SEC-28, SEC-63): a limit
 * counted by the key and by nothing the key states. Only a browser's session the first-party step keeps
 * is counted, once the call that opened it left something in it, so a call that leaves nothing, or
 * fails, costs nothing. A call that names a browser the key opened before is never counted, so the
 * browsers already open go on.
 *
 * Who the count holds depends on where the call comes from, since every browser of a site comes through
 * the one key and a brake any stranger can pull for everybody is a lock-out. A call from a connection
 * address the key is established at, the frontend's own server, is never refused here: it is held by
 * the counts by stated source, and the key's count passing its number is reported, not refused. A call
 * from an address new to the key is the key used from somewhere else, where the stated source cannot be
 * believed: past the number it is refused `overLimit` with the seconds to wait, and no session is
 * opened.
 *
 * Each call past the number, refused or not, is counted as a security event of its own type, by the key,
 * and the first of a minute writes an error line, which alerts. Nothing here runs inside a transaction:
 * the step comes before the layer opens one.
 */
final readonly class KeyBrowserLimit
{
    /** The seconds of one count's window. */
    private const int WINDOW_SECONDS = 60;

    /** The error line of a key past its number from an address new to it, whose calls are refused. */
    public const string REFUSED_LINE = 'A frontend\'s key opened more browsers\' sessions in a minute than its number';

    /** The error line of a key past its number from its own address, whose calls go on. */
    public const string PAST_LINE = 'A frontend\'s key opened more browsers\' sessions in a minute than its number, from an address it is established at: none is refused';

    /**
     * @param  RateLimiter  $limiter  Laravel's limiter, which asks a count and the wait to its end.
     * @param  RateLimitCounts  $counts  Counts, in one statement on the database, under the limiter's keys.
     * @param  SettingsReader  $settings  The number a minute.
     * @param  SecurityEvents  $events  Counts a call past the number.
     * @param  LoggerInterface  $log  The log, whose error line alerts.
     */
    public function __construct(
        private RateLimiter $limiter,
        private RateLimitCounts $counts,
        private SettingsReader $settings,
        private SecurityEvents $events,
        private LoggerInterface $log,
    ) {}

    /**
     * Whether a key may open a browser's session now: refused only for a call from an address the key is
     * not established at, once the browsers it kept this minute reach the number. Nothing is counted.
     *
     * @param  PublicId  $integrationKeyId  The key.
     * @param  bool  $established  Whether the call comes from an address the key is established at.
     * @return ?RefusalResponse Null where the browser may be opened; otherwise the refusal.
     */
    public function mayOpen(PublicId $integrationKeyId, bool $established): ?RefusalResponse
    {
        $most = $this->most();
        $count = $this->countOf($integrationKeyId);
        if ($established || ! $this->limiter->tooManyAttempts($count, $most)) {
            return null;
        }
        $this->past($integrationKeyId, $this->counts->count($count, self::WINDOW_SECONDS) - $most, $most, self::REFUSED_LINE);

        return new RefusalResponse(StandardRefusals::overLimit(), ['Retry-After' => (string) max(1, $this->limiter->availableIn($count))]);
    }

    /**
     * Count one browser's session a key kept, reporting a key past its number.
     *
     * @param  PublicId  $integrationKeyId  The key.
     */
    public function opened(PublicId $integrationKeyId): void
    {
        $most = $this->most();
        $beyond = $this->counts->count($this->countOf($integrationKeyId), self::WINDOW_SECONDS) - $most;
        if ($beyond > 0) {
            $this->past($integrationKeyId, $beyond, $most, self::PAST_LINE);
        }
    }

    /**
     * Report one call past the key's number: a security event, and the first of a window's error line.
     *
     * @param  PublicId  $integrationKeyId  The key.
     * @param  int  $beyond  How far past the number this call is, from one.
     * @param  int  $most  The number.
     * @param  string  $line  The error line.
     */
    private function past(PublicId $integrationKeyId, int $beyond, int $most, string $line): void
    {
        $this->events->countRefusal(SecurityEventType::KeyBrowsersOverLimit, $integrationKeyId->value);
        if ($beyond === 1) {
            $this->log->error($line, [
                'integrationKeyId' => $integrationKeyId->value,
                'browsersPerMinute' => $most,
            ]);
        }
    }

    /**
     * The number of browsers a minute.
     */
    private function most(): int
    {
        return max(1, $this->settings->integer(FirstPartySettings::BROWSERS_PER_KEY_PER_MINUTE));
    }

    /**
     * The limiter's name for a key's count.
     *
     * @param  PublicId  $integrationKeyId  The key.
     */
    private function countOf(PublicId $integrationKeyId): string
    {
        return 'firstPartyBrowsers:'.hash('sha256', $integrationKeyId->value);
    }
}
