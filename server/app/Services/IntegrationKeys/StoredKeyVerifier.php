<?php

declare(strict_types=1);

namespace App\Services\IntegrationKeys;

use App\Contracts\IntegrationKeyVerifier;
use App\Enums\IntegrationKeys\IntegrationKeyKind;
use App\Enums\RateLimits\SecurityEventKind;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Services\Audit\AuditPath;
use App\Services\RateLimits\SecurityEvents;
use App\Support\Api\VerifiedIntegrationKey;
use App\Support\IntegrationKeys\StatedClient;
use App\Support\PublicId;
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
 * browser it speaks for. A call of one from a connection address it has not called from before alerts
 * at once, as an error, beside the security event every key raises. And such a key that has outlived
 * its maker, who is gone, suspended or no longer holds every permission it was given, goes on working, so
 * that nobody is locked out of signing in, and is reported once: one security event naming the key,
 * which reaches the security events queue, and one alert, until that event is purged with its age. The
 * answer is a new key made by a current system admin, and this one revoked.
 *
 * A call by a key alone that an operation reading personal data answered with people's data is written
 * on the audit path as an export, naming the key (REP-7, AUD-2): the one record that a key pulled them.
 */
final readonly class StoredKeyVerifier implements IntegrationKeyVerifier
{
    /**
     * @param  IntegrationKeyService  $keys  Finds and compares the key.
     * @param  KeyHealth  $health  Stamps the call.
     * @param  AuditPath  $audit  Records a key's export.
     * @param  KeyAddresses  $addresses  Counts the call against its address.
     * @param  SecurityEvents  $events  Reports a first-party frontend's key that outlived its maker.
     * @param  LoggerInterface  $log  Where a first-party frontend's key alerts.
     */
    public function __construct(
        private IntegrationKeyService $keys,
        private KeyHealth $health,
        private AuditPath $audit,
        private KeyAddresses $addresses,
        private SecurityEvents $events,
        private LoggerInterface $log,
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
        $isNewAddress = $this->addresses->count($key, $calledFrom);
        if (IntegrationKeyKind::marked($key->givenPermissions())) {
            $this->watchMarked($key, $isNewAddress, $calledFrom);
        }

        return new VerifiedIntegrationKey($key->publicId());
    }

    /**
     * Record a key's export.
     *
     * @param  PublicId  $integrationKeyId  The key that called.
     * @param  int  $peopleCount  How many people the answer held.
     * @param  string  $sentTo  The address the answer went to.
     *
     * @throws \LogicException When no such key is stored.
     */
    #[\Override]
    public function recordExport(PublicId $integrationKeyId, int $peopleCount, string $sentTo): void
    {
        $key = $this->keys->find($integrationKeyId->value) ?? throw new \LogicException('A key that called is stored.');
        $this->audit->recordExport($key, $peopleCount, $sentTo);
    }

    /**
     * Alert for a first-party frontend's key called from a new address, and report it once where it has
     * outlived its maker.
     *
     * @param  IntegrationKey  $key  The live key that called, which holds the mark.
     * @param  bool  $isNewAddress  Whether the address it called from is new for it.
     * @param  string  $calledFrom  The address it called from.
     */
    private function watchMarked(IntegrationKey $key, bool $isNewAddress, string $calledFrom): void
    {
        if ($isNewAddress) {
            $this->log->error('A first-party frontend\'s key called from a new address', ['integrationKeyId' => $key->public_id, 'address' => $calledFrom]);
        }
        if (! $this->keys->standingOf($key)->outlivesMaker) {
            return;
        }
        if ($this->events->aboutKeys([SecurityEventKind::MarkedKeyOutlivesMaker], [$key->public_id], 1) !== []) {
            return;
        }
        $this->events->countRefusal(SecurityEventKind::MarkedKeyOutlivesMaker, $key->public_id);
        $this->log->error('A first-party frontend\'s key has outlived its maker and still passes on sign-ins: a current system admin makes a new key and revokes this one', ['integrationKeyId' => $key->public_id]);
    }
}
