<?php

declare(strict_types=1);

namespace App\Services\FirstParty;

use App\Contracts\SettingsReader;
use App\Enums\RateLimits\SecurityEventKind;
use App\Services\RateLimits\SecurityEvents;
use App\Support\Api\RefusalResponse;
use App\Support\Api\StandardRefusals;
use App\Support\FirstParty\FirstPartySettings;
use App\Support\PublicId;
use Illuminate\Cache\RateLimiter;
use Psr\Log\LoggerInterface;

/**
 * The browsers one frontend's key may open in a minute (docs/design.md SEC-7, SEC-28, SEC-63): a limit
 * counted by the key and by nothing the key states, so it holds whoever has the key. Each browser's
 * session the first-party step opens through a key is counted, in Laravel's limiter, before it is
 * opened; past the setting's number the call is refused `overLimit` with the seconds to wait, and no
 * session is opened. A call that names a browser the key opened before is never counted, so the
 * browsers already open go on.
 *
 * Each refusal is counted as a security event of its own kind, by the key, and the first refusal of a
 * minute writes an error line, which alerts. Nothing here runs inside a transaction: the step comes
 * before the layer opens one.
 */
final readonly class KeyBrowserLimit
{
    /** The seconds of one count's window. */
    private const int WINDOW_SECONDS = 60;

    /**
     * @param  RateLimiter  $limiter  Laravel's limiter, which counts.
     * @param  SettingsReader  $settings  The number a minute.
     * @param  SecurityEvents  $events  Counts a refusal.
     * @param  LoggerInterface  $log  The log, whose error line alerts.
     */
    public function __construct(
        private RateLimiter $limiter,
        private SettingsReader $settings,
        private SecurityEvents $events,
        private LoggerInterface $log,
    ) {}

    /**
     * Count one browser opened through a key, or refuse it.
     *
     * @param  PublicId  $integrationKeyId  The key.
     * @return ?RefusalResponse Null where the browser may be opened, counted; otherwise the refusal.
     */
    public function open(PublicId $integrationKeyId): ?RefusalResponse
    {
        $most = max(1, $this->settings->integer(FirstPartySettings::BROWSERS_PER_KEY_PER_MINUTE));
        $count = 'firstPartyBrowsers:'.hash('sha256', $integrationKeyId->value);
        if (! $this->limiter->tooManyAttempts($count, $most)) {
            $this->limiter->hit($count, self::WINDOW_SECONDS);

            return null;
        }
        $refused = $this->limiter->hit($count, self::WINDOW_SECONDS) - $most;
        $this->events->countRefusal(SecurityEventKind::KeyBrowsersOverLimit, $integrationKeyId->value);
        if ($refused === 1) {
            $this->log->error('A frontend\'s key opened more browsers\' sessions in a minute than its number', [
                'integrationKeyId' => $integrationKeyId->value,
                'browsersPerMinute' => $most,
            ]);
        }

        return new RefusalResponse(StandardRefusals::overLimit(), ['Retry-After' => (string) max(1, $this->limiter->availableIn($count))]);
    }
}
