<?php

declare(strict_types=1);

namespace App\Services\SignInPages;

use App\Contracts\SettingsReader;
use App\Enums\CredentialType;
use App\Enums\RateLimits\SecurityEventType;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\KeyAddresses;
use App\Services\RateLimits\AfterTransactions;
use App\Services\RateLimits\SecurityEvents;
use App\Support\Api\AddressDetails;
use App\Support\Api\Caller;
use App\Support\Api\RefusalResponse;
use App\Support\Api\StandardRefusals;
use App\Support\SignInPages\KeyAttemptSettings;
use Illuminate\Cache\RateLimiter;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Http\Request;
use Psr\Log\LoggerInterface;

/**
 * The numbers a first-party frontend's key is held to whatever it states (docs/design.md SEC-28, SEC-63):
 * the password checks it passes on a minute, and the sign-in and reset links it asks an hour, each for a
 * browser not yet known to the address typed.
 *
 * Every browser of a site comes through the site's one key, so a number that refused every call through
 * the key would be a brake any stranger at the frontend's forms could pull for everybody. Where the call
 * comes from matters, then. A call from a connection address the key is established at, the frontend's
 * own server ({@see KeyAddresses::isEstablished()}), is never refused here: it is held, as the server's
 * own pages hold a browser, by the counts by stated source and by the address typed, and the key's total
 * past its number is reported, not refused. A call from a connection address new to the key is the key
 * used from somewhere else, where the stated source cannot be believed, and is refused past the number.
 * A browser known to the address is never counted or refused here, and the flows keep the last way in
 * open past these numbers ({@see SignInFlows::askLink()}). A call of the server's pages names no key and
 * is never counted.
 *
 * A check is counted before it is made, outside any transaction, and the count is the limiter's own
 * increment, read back: so calls sent together are each counted before any is judged, and no number is
 * passed by as many calls as the server answers at once. A call refused gives its place back, so refused
 * calls do not lengthen the count. Each call past a number is a security event of a type of its own,
 * counted against the key's public id. The first in a window writes one error line for the key, which
 * alerts, and the rest of that window a warning, so a stranger past the number cannot fill the faults
 * list (SEC-28, R266). A call refused is answered `overLimit` with the seconds to wait. The numbers are
 * settings ({@see KeyAttemptSettings}). It keeps no state and is not a
 * singleton.
 */
final readonly class KeyAttemptLimits
{
    /** A minute, in seconds. */
    private const int MINUTE = 60;

    /** An hour, in seconds. */
    private const int HOUR = 3_600;

    /** The count of password checks. */
    private const string PASSWORD_CHECKS = 'passwordChecks';

    /** The count of link requests. */
    private const string LINK_REQUESTS = 'linkRequests';

    /**
     * @param  RateLimiter  $limiter  Laravel's limiter, which counts.
     * @param  Repository  $cache  The cache every server process shares, which holds a window's one error line.
     * @param  SettingsReader  $settings  The numbers.
     * @param  SecurityEvents  $events  Counts a call over a number.
     * @param  AfterTransactions  $after  Writes each security event and its line outside any transaction.
     * @param  IntegrationKeyService  $keys  Finds the key a call came through.
     * @param  KeyAddresses  $addresses  Whether the key is established at the call's connection address.
     * @param  LoggerInterface  $log  Where a key over a number is reported.
     * @param  ConnectionResolverInterface  $connections  Whose transactions a count is never made inside. Its default connection is asked at each call.
     */
    public function __construct(
        private RateLimiter $limiter,
        private Repository $cache,
        private SettingsReader $settings,
        private SecurityEvents $events,
        private AfterTransactions $after,
        private IntegrationKeyService $keys,
        private KeyAddresses $addresses,
        private LoggerInterface $log,
        private ConnectionResolverInterface $connections,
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
        if ($caller->credential === CredentialType::None) {
            return null;
        }

        return $caller->integrationKeyId?->value;
    }

    /**
     * Count one password check a key passes on for a browser not known to the address typed; null once
     * it is counted, and always for a call that came through no key. Past the number, a call from an
     * address the key is established at is reported and goes on.
     *
     * @param  Request  $request  The call.
     * @return ?RefusalResponse A refusal with code `overLimit` and the seconds to wait for a call from a
     *                          connection address new to the key, past its number.
     *
     * @throws \LogicException When a transaction is open, which could take the count back.
     */
    public function passwordCheck(Request $request): ?RefusalResponse
    {
        return $this->count($request, self::PASSWORD_CHECKS, self::MINUTE, KeyAttemptSettings::PASSWORD_CHECKS_PER_MINUTE, SecurityEventType::KeyPasswordChecksOverLimit, 'A frontend\'s key is past its number of password checks for browsers not known to the address');
    }

    /**
     * Count one sign-in or reset link a key asks for a browser not known to the address typed; null once
     * it is counted, and always for a call that came through no key. Past the number, a call from an
     * address the key is established at is reported and goes on. Where the address's own numbers then
     * refuse the ask, the flow gives its place back ({@see giveBackLinkRequest()}), so the key is counted
     * only for asks those numbers let go.
     *
     * @param  Request  $request  The call.
     * @return ?RefusalResponse A refusal with code `overLimit` and the seconds to wait for a call from a
     *                          connection address new to the key, past its number, which holds no place;
     *                          the flow still lets the address's last way in go.
     *
     * @throws \LogicException When a transaction is open, which could take the count back.
     */
    public function linkRequest(Request $request): ?RefusalResponse
    {
        return $this->count($request, self::LINK_REQUESTS, self::HOUR, KeyAttemptSettings::LINK_REQUESTS_PER_HOUR, SecurityEventType::KeyLinkRequestsOverLimit, 'A frontend\'s key is past its number of link requests for browsers not known to the address');
    }

    /**
     * Give back the place a link request took ({@see linkRequest()} answered null) when the address's
     * own numbers refused the ask; nothing for a call that came through no key.
     *
     * @param  Request  $request  The call.
     */
    public function giveBackLinkRequest(Request $request): void
    {
        $keyId = $this->keyOf($request);
        if ($keyId !== null) {
            $this->limiter->decrement(self::limiterKey(self::LINK_REQUESTS, $keyId), self::HOUR);
        }
    }

    /**
     * Count one call against a key's number: null within it; past it, the call is counted as a security
     * event and reported, and refused, giving its place back, only where it comes from a connection
     * address new to the key.
     *
     * @param  Request  $request  The call.
     * @param  string  $what  The count's name.
     * @param  int  $window  Its window, in seconds.
     * @param  string  $setting  The setting that holds its number.
     * @param  SecurityEventType  $type  The security event a call over it is.
     * @param  string  $words  The line a call over it writes.
     *
     * @throws \LogicException When a transaction is open.
     */
    private function count(Request $request, string $what, int $window, string $setting, SecurityEventType $type, string $words): ?RefusalResponse
    {
        $keyId = $this->keyOf($request);
        if ($keyId === null) {
            return null;
        }
        if ($this->connections->connection()->transactionLevel() > 0) {
            throw new \LogicException('A key\'s count is made outside any transaction, which could take it back: count first, then open the transaction.');
        }
        $limiterKey = self::limiterKey($what, $keyId);
        if ($this->limiter->hit($limiterKey, $window) <= $this->settings->integer($setting)) {
            return null;
        }
        $established = $this->isEstablished($request, $keyId);
        if (! $established) {
            $this->limiter->decrement($limiterKey, $window);
        }
        $wait = max(1, $this->limiter->availableIn($limiterKey));
        $context = [
            'integrationKeyId' => $keyId,
            'securityEvent' => $type->value,
            'fromEstablishedAddress' => $established,
            'secondsToWait' => $wait,
        ];
        $this->after->run(function () use ($type, $keyId, $limiterKey, $wait, $words, $context): void {
            $this->events->countRefusal($type, $keyId);
            if ($this->cache->add($limiterKey.':reported', true, $wait)) {
                $this->log->error($words, $context);
            } else {
                $this->log->warning($words, $context);
            }
        });

        return $established ? null : new RefusalResponse(StandardRefusals::overLimit(), ['Retry-After' => (string) $wait]);
    }

    /**
     * Whether the key a call came through is established at the call's connection address. A key that is
     * not stored, or a call whose connection was not read, is not.
     *
     * @param  Request  $request  The call.
     * @param  string  $keyId  The key's public id.
     */
    private function isEstablished(Request $request, string $keyId): bool
    {
        $key = $this->keys->find($keyId);
        if ($key === null) {
            return false;
        }
        try {
            $connection = AddressDetails::of($request)->connectionAddress;
        } catch (\LogicException) {
            return false;
        }

        return $this->addresses->isEstablished($key, $connection);
    }

    /**
     * The name a key's count is kept under in the limiter: by the count's name and the SHA-256 of the
     * key's public id.
     *
     * @param  string  $what  The count's name: `passwordChecks` or `linkRequests`.
     * @param  string  $keyId  The key's public id.
     */
    public static function limiterKey(string $what, string $keyId): string
    {
        return 'signInByKey:'.$what.':'.hash('sha256', $keyId);
    }
}
