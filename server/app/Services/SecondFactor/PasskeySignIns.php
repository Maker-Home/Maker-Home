<?php

declare(strict_types=1);

namespace App\Services\SecondFactor;

use App\Models\People\Person;
use App\Models\SecondFactor\Passkey;
use App\Support\SecondFactor\PasskeyCeremony;
use App\Support\SecondFactor\PasskeyOrigin;
use Illuminate\Database\ConnectionResolverInterface;
use Laravel\Passkeys\Exceptions\InvalidPasskeyException;
use ParagonIE\ConstantTime\Base64UrlSafe;
use Psr\Log\LoggerInterface;
use Webauthn\AuthenticatorAssertionResponse;
use Webauthn\Exception\WebauthnException;

/**
 * Signing a person in with a passkey alone (SEC-70, SEC-2, SEC-16): the challenge, begun for
 * nobody, and the check of its answer, which names the passkey that signs the person in.
 *
 * The challenge allows every credential and requires user verification, and is noted by the server as a
 * sign-in's for one answer. An answer passes only when all of these hold: the challenge is one this
 * server began as a sign-in's and it is taken back now, for the first time and within its time; the
 * credential is a passkey on record of the request's address; that passkey signs a person in by itself,
 * registered with user verification and not said to be other than discoverable; the answer's user handle
 * is there and is the handle of the passkey's own person, so the credential is that person's; and the
 * passkeys library's check passes, which verifies the signature over the challenge from the address's
 * origin, the user verification flag that the challenge requires, and the authenticator's counter, which
 * it keeps. Any other answer passes nothing, and which part was wrong is said in the log alone. It counts
 * nothing and signs nobody in: the answer is counted by its source before it is checked, and whether the
 * person may sign in is decided after. Taking the challenge back is a claim, so a check runs outside any
 * transaction and opens the library's own for the counter.
 */
final readonly class PasskeySignIns
{
    /**
     * @param  SecondFactorService  $factors  The handle of a person, as their passkeys hold it.
     * @param  ConnectionResolverInterface  $connections  Whether a transaction is open. Its default connection is asked at each call.
     */
    public function __construct(
        private PasskeySignInOptions $options,
        private PasskeyCeremonies $ceremonies,
        private VerifyPasskeyForOrigin $verifyPasskey,
        private SecondFactorService $factors,
        private PasskeyOrigin $address,
        private ConnectionResolverInterface $connections,
        private LoggerInterface $log,
    ) {}

    /**
     * Begin a sign-in's challenge: the options to keep in the browser's session and to hand to the browser.
     */
    public function begin(): PasskeyCeremony
    {
        return $this->ceremonies->beginSignIn(($this->options)());
    }

    /**
     * Check an answer to a sign-in's challenge.
     *
     * @param  ?string  $kept  What the browser's session kept of the challenge; null where it kept none.
     * @param  string  $answer  The browser's public-key credential, as JSON.
     * @return ?Passkey The passkey that answered, whose person it names; null for any answer that does not pass.
     *
     * @throws \LogicException When a transaction is open, since the challenge's use is claimed before it.
     */
    public function check(?string $kept, #[\SensitiveParameter] string $answer): ?Passkey
    {
        if ($this->connections->connection()->transactionLevel() > 0) {
            throw new \LogicException('A passkey sign-in is checked outside any transaction: check first, then open the transaction.');
        }
        $options = $kept === null ? null : $this->ceremonies->takeSignIn($kept);
        $credential = $options === null ? null : SecondFactorService::credentialOf($answer);
        if ($options === null || $credential === null || ! $credential->response instanceof AuthenticatorAssertionResponse) {
            return $this->refused('no challenge waits for it, or it is not an answer to one', null);
        }
        $passkey = Passkey::query()
            ->where('credential_id', Base64UrlSafe::encodeUnpadded($credential->rawId))
            ->where('origin', $this->address->origin())
            ->first();
        if ($passkey === null) {
            return $this->refused('no passkey of this address answered', null);
        }
        if (! $passkey->signsIn()) {
            return $this->refused('the passkey is a second factor alone', $passkey);
        }
        $person = Person::query()->whereKey($passkey->person_id)->first();
        if ($person === null) {
            return $this->refused('the passkey names nobody', $passkey);
        }
        $owner = $this->factors->ownerOf($person);
        $handle = $credential->response->userHandle;
        if ($handle === null || $handle === '' || ! hash_equals($owner->getPasskeyUserHandle(), $handle)) {
            return $this->refused('the answer\'s user handle is not the passkey\'s person', $passkey);
        }
        try {
            ($this->verifyPasskey)($credential, $options, $owner);
        } catch (InvalidPasskeyException|WebauthnException|\InvalidArgumentException) {
            return $this->refused('the passkeys library refused the answer', $passkey);
        }

        return $passkey;
    }

    /**
     * Log an answer that did not pass, and pass nothing.
     *
     * @param  string  $why  What did not hold, for the log alone.
     */
    private function refused(string $why, ?Passkey $passkey): null
    {
        $this->log->warning('Passkey sign-in refused', ['reason' => $why, 'passkeyId' => $passkey?->public_id]);

        return null;
    }
}
