<?php

declare(strict_types=1);

namespace App\Services\SignInPages;

use App\Contracts\SettingsReader;
use App\Enums\CredentialKind;
use App\Enums\RateLimits\SecurityEventKind;
use App\Services\RateLimits\AfterTransactions;
use App\Services\RateLimits\SecurityEvents;
use App\Support\Api\Caller;
use App\Support\Api\RefusalResponse;
use App\Support\Api\StandardRefusals;
use App\Support\SignInPages\KeyAttemptSettings;
use Illuminate\Cache\RateLimiter;
use Illuminate\Http\Request;
use Psr\Log\LoggerInterface;

/**
 * The numbers a first-party frontend's key is held to whatever it states (docs/design.md SEC-28, SEC-63):
 * the password checks it passes on a minute, and the sign-in and reset links it asks an hour, each for a
 * browser not yet known to the address typed.
 *
 * A frontend's key states the browser's address, so every count by source, and the wait after wrong
 * passwords kept for an address and a source, are in the hands of whoever holds the key. These counts are
 * by the key, which it cannot state away. A browser known to the address is never counted or refused
 * here, so the people who have signed in before go on while a stolen key is held. The flows ask here for
 * a call that came through a key; a call of the server's own pages names no key, and is never counted.
 *
 * A check is counted before it is made, outside any transaction. Over a number the call is answered
 * `overLimit` with the seconds to wait; the refusal is a security event of a kind of its own, counted
 * against the key's public id, which the security events queue raises at once, and an error line,
 * which alerts. The numbers are settings ({@see KeyAttemptSettings}). It keeps no state and is not a
 * singleton.
 */
final readonly class KeyAttemptLimits
{
    /** A minute, in seconds. */
    private const int MINUTE = 60;

    /** An hour, in seconds. */
    private const int HOUR = 3_600;

    /**
     * @param  RateLimiter  $limiter  Laravel's limiter, which counts.
     * @param  SettingsReader  $settings  The numbers.
     * @param  SecurityEvents  $events  Counts a call over a number.
     * @param  AfterTransactions  $after  Writes each count outside any transaction.
     * @param  LoggerInterface  $log  Where a key over a number is reported.
     */
    public function __construct(
        private RateLimiter $limiter,
        private SettingsReader $settings,
        private SecurityEvents $events,
        private AfterTransactions $after,
        private LoggerInterface $log,
    ) {}

    /**
     * The public id of the integration key a call came through, alone or beside a token; null for a call
     * that came through none, as a call of the server's pages does.
     *
     * @param  Request  $request  The call.
     */
    public function keyOf(Request $request): ?string
    {
        try {
            $caller = Caller::of($request);
        } catch (\LogicException) {
            return null;
        }
        if ($caller->credential === CredentialKind::None) {
            return null;
        }

        return $caller->integrationKeyId?->value;
    }

    /**
     * Count one password check a key passes on for a browser not known to the address typed; null once
     * it is counted, and always for a call that came through no key.
     *
     * @param  Request  $request  The call.
     */
    public function passwordCheck(Request $request): ?RefusalResponse
    {
        return $this->count($request, 'passwordChecks', self::MINUTE, KeyAttemptSettings::PASSWORD_CHECKS_PER_MINUTE, SecurityEventKind::KeyPasswordChecksOverLimit, 'A frontend\'s key is past its number of password checks for browsers not known to the address');
    }

    /**
     * Count one sign-in or reset link a key asks for a browser not known to the address typed; null once
     * it is counted, and always for a call that came through no key.
     *
     * @param  Request  $request  The call.
     */
    public function linkRequest(Request $request): ?RefusalResponse
    {
        return $this->count($request, 'linkRequests', self::HOUR, KeyAttemptSettings::LINK_REQUESTS_PER_HOUR, SecurityEventKind::KeyLinkRequestsOverLimit, 'A frontend\'s key is past its number of link requests for browsers not known to the address');
    }

    /**
     * Count one call against a key's number, refusing it past the number.
     *
     * @param  Request  $request  The call.
     * @param  string  $what  The count's name.
     * @param  int  $window  Its window, in seconds.
     * @param  string  $setting  The setting that holds its number.
     * @param  SecurityEventKind  $kind  The security event a call over it is.
     * @param  string  $words  The error line a call over it writes.
     */
    private function count(Request $request, string $what, int $window, string $setting, SecurityEventKind $kind, string $words): ?RefusalResponse
    {
        $keyId = $this->keyOf($request);
        if ($keyId === null) {
            return null;
        }
        $limiterKey = 'signInByKey:'.$what.':'.hash('sha256', $keyId);
        if ($this->limiter->tooManyAttempts($limiterKey, $this->settings->integer($setting))) {
            $wait = max(1, $this->limiter->availableIn($limiterKey));
            $this->after->run(function () use ($kind, $keyId): void {
                $this->events->countRefusal($kind, $keyId);
            });
            $this->log->error($words, [
                'integrationKeyId' => $keyId,
                'securityEvent' => $kind->value,
                'secondsToWait' => $wait,
            ]);

            return new RefusalResponse(StandardRefusals::overLimit(), ['Retry-After' => (string) $wait]);
        }
        $this->after->run(function () use ($limiterKey, $window): void {
            $this->limiter->hit($limiterKey, $window);
        });

        return null;
    }
}
