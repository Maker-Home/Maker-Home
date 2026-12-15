<?php

declare(strict_types=1);

namespace App\Services\SecondFactor;

use App\Models\People\Person;
use App\Support\SecondFactor\PasskeyCeremony;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\ConnectionResolverInterface;
use Laravel\Passkeys\Passkeys;
use Laravel\Passkeys\Support\WebAuthn;
use Webauthn\PublicKeyCredentialCreationOptions;
use Webauthn\PublicKeyCredentialRequestOptions;

/**
 * The passkey ceremonies this server began (docs/design.md SEC-2, D170): each one is noted in the cache
 * shared by every server process when it begins, with its type (a registration or a check) and the
 * person it was begun for, and is taken back once, by that person, as that type. The note lasts as long
 * as the page that began it waits for its answer and the passkeys' timeout after that, apart from the
 * timeout handed to the browser, so a person who takes their time on the page is not refused. So an answer is checked only against a challenge this server made for the same person and the
 * same ceremony, within its time, and a challenge answered once cannot be answered again: the library
 * checks the answer against the options it is handed and keeps no record of which it made, and its
 * reader of options would build a check out of a registration's.
 *
 * A sign-in by a passkey alone (SEC-70) is a ceremony begun for nobody, since the passkey names its person
 * only when it answers: it is noted as a sign-in's, and taken back once, as one ({@see beginSignIn()}).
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

    /** What a sign-in's ceremony is noted as, in place of a person. */
    private const string SIGN_IN = 'signIn';

    /** How long a page that began a ceremony waits for its answer, in seconds: a sign-in in progress, a set-up. */
    public const int PAGE_WAITS_SECONDS = 600;

    /**
     * @param  Repository  $cache  The cache every server process shares.
     * @param  ConnectionResolverInterface  $connections  Whose transaction a claim must not be in. Its default connection is asked at each call.
     */
    public function __construct(
        private Repository $cache,
        private ConnectionResolverInterface $connections,
    ) {}

    /**
     * Note the start of a ceremony for a person, and give its options to keep and to hand to the browser.
     *
     * @param  PublicKeyCredentialCreationOptions|PublicKeyCredentialRequestOptions  $options  The options the library made.
     * @param  Person  $person  Whom the ceremony is for.
     */
    public function begin(PublicKeyCredentialCreationOptions|PublicKeyCredentialRequestOptions $options, Person $person): PasskeyCeremony
    {
        return $this->issue($options, self::note($options::class, $person->public_id));
    }

    /**
     * Note the start of a sign-in by a passkey alone, begun for nobody, and give its options to keep and
     * to hand to the browser.
     *
     * @param  PublicKeyCredentialRequestOptions  $options  The options of the sign-in's challenge.
     */
    public function beginSignIn(PublicKeyCredentialRequestOptions $options): PasskeyCeremony
    {
        return $this->issue($options, self::note($options::class, self::SIGN_IN));
    }

    /**
     * Take back a sign-in's ceremony for its one answer; null when this server did not begin it as a
     * sign-in's, its time is past, or it was taken already.
     *
     * @param  string  $kept  The options as {@see beginSignIn()} gave them to keep.
     *
     * @throws \LogicException When a transaction is open.
     */
    public function takeSignIn(string $kept): ?PublicKeyCredentialRequestOptions
    {
        return $this->claim($kept, PublicKeyCredentialRequestOptions::class, self::note(PublicKeyCredentialRequestOptions::class, self::SIGN_IN));
    }

    /**
     * Take back a ceremony's options for its one answer; null when this server did not begin it, began
     * it for another person or as another type, its time is past, or it was taken already.
     *
     * @template TOptions of PublicKeyCredentialCreationOptions|PublicKeyCredentialRequestOptions
     *
     * @param  string  $kept  The options as {@see begin()} gave them to keep.
     * @param  class-string<TOptions>  $class  The type of ceremony.
     * @param  Person  $person  Who answers it.
     * @return ?TOptions
     *
     * @throws \LogicException When a transaction is open.
     */
    public function take(string $kept, string $class, Person $person): ?object
    {
        return $this->claim($kept, $class, self::note($class, $person->public_id));
    }

    /**
     * Note a ceremony's start under what it is noted as, and give its options to keep and to hand to the
     * browser.
     *
     * @param  PublicKeyCredentialCreationOptions|PublicKeyCredentialRequestOptions  $options  The options the library made.
     * @param  string  $note  What it is noted as ({@see note()}).
     */
    private function issue(PublicKeyCredentialCreationOptions|PublicKeyCredentialRequestOptions $options, string $note): PasskeyCeremony
    {
        $kept = WebAuthn::toJson($options);
        $this->cache->put(self::ISSUED.hash('sha256', $kept), $note, $this->lifeSeconds());

        return new PasskeyCeremony($kept, WebAuthn::toBrowserArray($options));
    }

    /**
     * Take back a ceremony noted as given, once.
     *
     * @template TOptions of PublicKeyCredentialCreationOptions|PublicKeyCredentialRequestOptions
     *
     * @param  string  $kept  The options as they were given to keep.
     * @param  class-string<TOptions>  $class  The type of ceremony.
     * @param  string  $note  What it must have been noted as ({@see note()}).
     * @return ?TOptions
     *
     * @throws \LogicException When a transaction is open.
     */
    private function claim(string $kept, string $class, string $note): ?object
    {
        if ($this->connections->connection()->transactionLevel() > 0) {
            throw new \LogicException('A passkey ceremony is taken back outside any transaction: check first, then open the transaction.');
        }
        $hash = hash('sha256', $kept);
        $issued = $this->cache->get(self::ISSUED.$hash);
        if (! is_string($issued) || ! hash_equals($issued, $note) || ! $this->cache->add(self::USED.$hash, true, $this->lifeSeconds())) {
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
     * Whether an answer is to a ceremony that still waits: one this server began for the person as this
     * type, not yet taken and within its time, whose challenge the answer names. It claims nothing, so an
     * answer to a challenge that is gone or was replaced by the page drawn again can be told apart from a
     * wrong one, before anything is counted.
     *
     * @param  string  $kept  The options as {@see begin()} gave them to keep.
     * @param  class-string<PublicKeyCredentialCreationOptions|PublicKeyCredentialRequestOptions>  $class  The type of ceremony.
     * @param  Person  $person  Who answers it.
     * @param  string  $answer  The browser's public-key credential, as JSON.
     */
    public function waitsFor(string $kept, string $class, Person $person, #[\SensitiveParameter] string $answer): bool
    {
        $note = $this->cache->get(self::ISSUED.hash('sha256', $kept));
        if (! is_string($note) || ! hash_equals($note, self::note($class, $person->public_id))) {
            return false;
        }
        $options = json_decode($kept, true);
        $credential = json_decode($answer, true);
        $clientData = is_array($credential) && is_array($credential['response'] ?? null) && is_string($credential['response']['clientDataJSON'] ?? null)
            ? json_decode(self::fromBase64Url($credential['response']['clientDataJSON']), true)
            : null;

        return is_array($options) && is_string($options['challenge'] ?? null) && is_array($clientData) && is_string($clientData['challenge'] ?? null)
            && hash_equals(self::fromBase64Url($options['challenge']), self::fromBase64Url($clientData['challenge']));
    }

    /**
     * The bytes of a base64url text, padded or not; empty for text that is not one.
     *
     * @param  string  $text  The text.
     */
    private static function fromBase64Url(string $text): string
    {
        $bytes = base64_decode(strtr($text, '-_', '+/'), true);

        return $bytes === false ? '' : $bytes;
    }

    /**
     * What a ceremony is noted as: its type and its person, or that it is a sign-in's.
     *
     * @param  class-string  $class  The type of options.
     * @param  string  $for  The person's public id, or {@see SIGN_IN}.
     */
    private static function note(string $class, string $for): string
    {
        return $class.'|'.$for;
    }

    /**
     * How long a ceremony's note is kept, in whole seconds: its page's wait and the passkeys' timeout.
     */
    private function lifeSeconds(): int
    {
        return self::PAGE_WAITS_SECONDS + max(1, intdiv(Passkeys::timeout(), 1000));
    }
}
