<?php

declare(strict_types=1);

namespace App\Services\SecondFactor;

use App\Models\People\Person;
use App\Support\SecondFactor\PasskeyCeremony;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\ConnectionInterface;
use Laravel\Passkeys\Passkeys;
use Laravel\Passkeys\Support\WebAuthn;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialRequestOptions;

/**
 * The passkey ceremonies this server began (docs/design.md SEC-2, D170): each one is noted in the cache
 * shared by every server process when it begins, with its kind (a registration or a check) and the
 * person it was begun for, for the passkeys' timeout, and is taken back once, by that person, as that
 * kind. So an answer is checked only against a challenge this server made for the same person and the
 * same ceremony, within its time, and a challenge answered once cannot be answered again: the library
 * checks the answer against the options it is handed and keeps no record of which it made, and its
 * reader of options would build a check out of a registration's.
 *
 * Taking a ceremony back is a claim that must hold whatever the caller does next, so it is never made
 * inside a transaction, whose rollback would take it along: {@see take()} throws when one is open.
 */
final readonly class PasskeyCeremonies
{
    /** What a ceremony's note is kept under in the cache, before the hash of its options. */
    private const string ISSUED = 'secondFactor.passkeyCeremony.issued.';

    /** What a ceremony's use is kept under in the cache, before the hash of its options. */
    private const string USED = 'secondFactor.passkeyCeremony.used.';

    /**
     * @param  Repository  $cache  The cache every server process shares.
     * @param  ConnectionInterface  $database  Whose transaction a claim must not be in.
     */
    public function __construct(
        private Repository $cache,
        private ConnectionInterface $database,
    ) {}

    /**
     * Note the start of a ceremony for a person, and give its options to keep and to hand to the browser.
     *
     * @param  PublicKeyCredentialCreationOptions|PublicKeyCredentialRequestOptions  $options  The options the library made.
     * @param  Person  $person  Whom the ceremony is for.
     */
    public function begin(PublicKeyCredentialCreationOptions|PublicKeyCredentialRequestOptions $options, Person $person): PasskeyCeremony
    {
        $kept = WebAuthn::toJson($options);
        $this->cache->put(self::ISSUED.hash('sha256', $kept), self::note($options::class, $person), $this->lifeSeconds());

        return new PasskeyCeremony($kept, WebAuthn::toBrowserArray($options));
    }

    /**
     * Take back a ceremony's options for its one answer; null when this server did not begin it, began
     * it for another person or as another kind, its time is past, or it was taken already.
     *
     * @template TOptions of PublicKeyCredentialCreationOptions|PublicKeyCredentialRequestOptions
     *
     * @param  string  $kept  The options as {@see begin()} gave them to keep.
     * @param  class-string<TOptions>  $class  The kind of ceremony.
     * @param  Person  $person  Who answers it.
     * @return ?TOptions
     *
     * @throws \LogicException When a transaction is open.
     */
    public function take(string $kept, string $class, Person $person): ?object
    {
        if ($this->database->transactionLevel() > 0) {
            throw new \LogicException('A passkey ceremony is taken back outside any transaction: check first, then open the transaction.');
        }
        $hash = hash('sha256', $kept);
        $note = $this->cache->get(self::ISSUED.$hash);
        if (! is_string($note) || ! hash_equals($note, self::note($class, $person)) || ! $this->cache->add(self::USED.$hash, true, $this->lifeSeconds())) {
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
     * What a ceremony is noted as: its kind and its person.
     *
     * @param  class-string  $class  The kind of options.
     * @param  Person  $person  The person.
     */
    private static function note(string $class, Person $person): string
    {
        return $class.'|'.$person->public_id;
    }

    /**
     * How long a ceremony may take, in whole seconds: the passkeys' timeout.
     */
    private function lifeSeconds(): int
    {
        return max(1, intdiv(Passkeys::timeout(), 1000));
    }
}
