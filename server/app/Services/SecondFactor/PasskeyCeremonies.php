<?php

declare(strict_types=1);

namespace App\Services\SecondFactor;

use App\Support\SecondFactor\PasskeyCeremony;
use Illuminate\Contracts\Cache\Repository;
use Laravel\Passkeys\Passkeys;
use Laravel\Passkeys\Support\WebAuthn;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialRequestOptions;

/**
 * The passkey ceremonies this server began (docs/design.md SEC-2, D170): each one's options are noted in
 * the cache shared by every server process when it begins, for the passkeys' timeout, and are taken back
 * once. So an answer is checked only against a challenge this server made, within its time, and a
 * challenge answered once cannot be answered again: the library checks the answer against the options it
 * is handed and keeps no record of which it made.
 */
final readonly class PasskeyCeremonies
{
    /** What a ceremony's note is kept under in the cache, before the hash of its options. */
    private const string ISSUED = 'secondFactor.passkeyCeremony.issued.';

    /** What a ceremony's use is kept under in the cache, before the hash of its options. */
    private const string USED = 'secondFactor.passkeyCeremony.used.';

    /**
     * @param  Repository  $cache  The cache every server process shares.
     */
    public function __construct(private Repository $cache) {}

    /**
     * Note the start of a ceremony, and give its options to keep and to hand to the browser.
     *
     * @param  PublicKeyCredentialCreationOptions|PublicKeyCredentialRequestOptions  $options  The options the library made.
     */
    public function begin(PublicKeyCredentialCreationOptions|PublicKeyCredentialRequestOptions $options): PasskeyCeremony
    {
        $kept = WebAuthn::toJson($options);
        $this->cache->put(self::ISSUED.hash('sha256', $kept), true, $this->lifeSeconds());

        return new PasskeyCeremony($kept, WebAuthn::toBrowserArray($options));
    }

    /**
     * Take back a ceremony's options for its one answer; null when this server did not begin it, its
     * time is past, it was taken already, or what came back is not such options.
     *
     * @template TOptions of PublicKeyCredentialCreationOptions|PublicKeyCredentialRequestOptions
     *
     * @param  string  $kept  The options as {@see begin()} gave them to keep.
     * @param  class-string<TOptions>  $class  The kind of ceremony.
     * @return ?TOptions
     */
    public function take(string $kept, string $class): ?object
    {
        $hash = hash('sha256', $kept);
        if ($this->cache->get(self::ISSUED.$hash) !== true || ! $this->cache->add(self::USED.$hash, true, $this->lifeSeconds())) {
            return null;
        }
        $this->cache->forget(self::ISSUED.$hash);
        try {
            $options = WebAuthn::fromJson($kept, $class);
        } catch (\Throwable) {
            return null;
        }

        return $options instanceof $class ? $options : null;
    }

    /**
     * How long a ceremony may take, in whole seconds: the passkeys' timeout.
     */
    private function lifeSeconds(): int
    {
        return max(1, intdiv(Passkeys::timeout(), 1000));
    }
}
