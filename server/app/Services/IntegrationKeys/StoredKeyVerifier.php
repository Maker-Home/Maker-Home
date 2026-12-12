<?php

declare(strict_types=1);

namespace App\Services\IntegrationKeys;

use App\Contracts\IntegrationKeyVerifier;
use App\Contracts\NamedLock;
use App\Enums\IntegrationKeys\IntegrationKeyType;
use App\Enums\IntegrationKeys\KeyAddressSeen;
use App\Enums\RateLimits\SecurityEventType;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Services\RateLimits\SecurityEvents;
use App\Support\Api\VerifiedIntegrationKey;
use App\Support\IntegrationKeys\StatedClient;
use App\Support\System\AlertHandler;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Log\LoggerInterface;

/**
 * Checks a key sent in `MH-Integration-Key` against the stored keys (docs/design.md API-22, INT-14): the
 * API layer's caller-identifying step asks it, for a key alone and for a frontend's key beside a
 * person's token alike (API-17).
 *
 * A live key is stamped as having called, at most once a minute ({@see KeyHealth}), with what its
 * program said of itself in its `User-Agent` ({@see StatedClient}), and its call is
 * counted against the address it came from, which raises a security event when the key has not called
 * from there before ({@see KeyAddresses}). A value that is no
 * key, a wrong secret behind a right short id, and a key revoked or past its end are all the same
 * answer, none, which the step refuses as `noCredential` and counts as a refused credential.
 *
 * A first-party frontend's key, one that holds `system.signIn.pass` and so passes on what people type to
 * sign in (API-13, SEC-28), is watched more closely, since whoever holds it can try passwords for every
 * browser it speaks for. Its first call, from the first address it ever calls from, alerts at once, as an
 * error, once for each key: a key that signs people in went into use, and from where. A call of one from
 * a connection address it has not called from before alerts at once as well, beside the security event
 * every key raises. Each alert is about the key and the address, as they are counted
 * ({@see KeyAddresses::countedAs()}: a private network is one address), so two keys or two addresses
 * are two alerts. The address is the connection's, read before any address the key states is believed,
 * so a thief who states the frontend's usual address still alerts.
 *
 * Such a key that has outlived its maker, who is gone, suspended or no longer holds every permission it
 * was given, goes on working, so that nobody is locked out of signing in, and is reported once for each
 * spell of outliving its maker: one security event naming the key and its maker, which reaches the
 * security events list, and one alert about the key. The claim to report is taken under a lock on the
 * key, so two calls at once report once. Once the key no longer outlives its maker, because the maker's
 * holding was given again or another admin replaced the key and so became its maker, the claim is
 * forgotten, and the next spell is reported again; a new maker is a claim of its own. The answer is a new
 * key made by a current system admin, and this one revoked.
 */
final readonly class StoredKeyVerifier implements IntegrationKeyVerifier
{
    /** The first line a first-party frontend's key alerts with, from the first address it calls from. */
    public const string WENT_INTO_USE = 'A key that signs people in went into use';

    /** The line a first-party frontend's key alerts with from an address it has not called from before. */
    public const string NEW_ADDRESS = 'A key that signs people in called from a new address';

    /** The line a first-party frontend's key alerts with, once for each spell of outliving its maker. */
    public const string OUTLIVES_MAKER = 'A key that signs people in has outlived its maker and still passes on sign-ins: a current system admin makes a new key and revokes this one';

    /** How long a claim to report a key waits for another claim of the same key, in seconds. */
    private const float CLAIM_WAIT_SECONDS = 5.0;

    /** How many of a key's reports are read to find its maker's: one for each maker it has had, at most. */
    private const int MAKERS_READ = 50;

    /**
     * @param  IntegrationKeyService  $keys  Finds and compares the key.
     * @param  KeyHealth  $health  Stamps the call.
     * @param  KeyAddresses  $addresses  Counts the call against its address.
     * @param  SecurityEvents  $events  Reports a first-party frontend's key that outlived its maker.
     * @param  LoggerInterface  $log  Where a first-party frontend's key alerts.
     * @param  ConnectionResolverInterface  $connections  The transaction a claim to report is taken in. Its default connection is asked at each call.
     * @param  NamedLock  $locks  Puts two claims to report one key one after the other.
     */
    public function __construct(
        private IntegrationKeyService $keys,
        private KeyHealth $health,
        private KeyAddresses $addresses,
        private SecurityEvents $events,
        private LoggerInterface $log,
        private ConnectionResolverInterface $connections,
        private NamedLock $locks,
    ) {}

    /**
     * The key a presented value is, when it is a live key.
     *
     * @param  string  $presentedKey  The header's value, exactly as sent.
     * @param  string  $calledFrom  The address the call came from.
     * @param  ?string  $userAgent  The call's `User-Agent` header, exactly as sent; null where none came.
     */
    #[\Override]
    public function verify(#[\SensitiveParameter] string $presentedKey, string $calledFrom, ?string $userAgent): ?VerifiedIntegrationKey
    {
        $key = $this->keys->liveKeyOf($presentedKey);
        if ($key === null) {
            return null;
        }
        $this->health->stamp($key, StatedClient::of($userAgent));

        return $this->counted($key, $calledFrom);
    }

    /**
     * The key a frontend carries for a browser, when it is a live key, stamped with what its own program
     * last said of itself left as it was.
     *
     * @param  string  $presentedKey  The header's value, exactly as sent.
     * @param  string  $calledFrom  The address the frontend states for the browser.
     */
    #[\Override]
    public function verifyCarried(#[\SensitiveParameter] string $presentedKey, string $calledFrom): ?VerifiedIntegrationKey
    {
        $key = $this->keys->liveKeyOf($presentedKey);
        if ($key === null) {
            return null;
        }
        $this->health->stampKeepingClient($key);

        return $this->counted($key, $calledFrom);
    }

    /**
     * A live key's call counted against its address, and watched where it is a first-party frontend's.
     *
     * @param  IntegrationKey  $key  The live key that called.
     * @param  string  $calledFrom  The address the call came from.
     */
    private function counted(IntegrationKey $key, string $calledFrom): VerifiedIntegrationKey
    {
        $seen = $this->addresses->count($key, $calledFrom);
        if (IntegrationKeyType::marked($key->listGrantedPermissions())) {
            $this->watchMarked($key, $seen, KeyAddresses::countedAs($calledFrom));
        }

        return new VerifiedIntegrationKey($key->publicId(), IntegrationKeyType::of($key->listGrantedPermissions()));
    }

    /**
     * Alert for a first-party frontend's key that went into use or called from a new address, and report
     * it once for each spell of outliving its maker.
     *
     * @param  IntegrationKey  $key  The live key that called, which holds the mark.
     * @param  KeyAddressSeen  $seen  What the call said of the address it came from.
     * @param  string  $address  The address it called from, as it is counted.
     */
    private function watchMarked(IntegrationKey $key, KeyAddressSeen $seen, string $address): void
    {
        if ($seen !== KeyAddressSeen::Known) {
            $this->log->error($seen === KeyAddressSeen::First ? self::WENT_INTO_USE : self::NEW_ADDRESS, [
                'integrationKeyId' => $key->public_id,
                'address' => $address,
                AlertHandler::ABOUT => "integration key {$key->public_id} from {$address}",
            ]);
        }
        $claim = $key->public_id.' '.$key->made_by_person;
        if (! $this->keys->getStatus($key)->outlivesMaker) {
            $this->events->forget(SecurityEventType::MarkedKeyOutlivesMaker, $claim);

            return;
        }
        $claimed = $this->connections->connection()->transaction(function () use ($key, $claim): bool {
            if (! $this->locks->acquireForTransaction('integrationKey.outlivesMaker.'.$key->id, self::CLAIM_WAIT_SECONDS, $this->connections->connection())) {
                return false;
            }
            foreach ($this->events->aboutKeys([SecurityEventType::MarkedKeyOutlivesMaker], [$key->public_id], self::MAKERS_READ) as $reported) {
                if ($reported->subject === $claim) {
                    return false;
                }
            }
            $this->events->countRefusal(SecurityEventType::MarkedKeyOutlivesMaker, $claim);

            return true;
        });
        if ($claimed) {
            $this->log->error(self::OUTLIVES_MAKER, ['integrationKeyId' => $key->public_id, 'madeByPersonId' => $key->made_by_person, AlertHandler::ABOUT => "integration key {$key->public_id}"]);
        }
    }
}
