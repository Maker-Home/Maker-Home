<?php

declare(strict_types=1);

namespace App\Services\SecondFactor;

use App\Contracts\HookAnnouncer;
use App\Contracts\NamedLock;
use App\Contracts\People\SecondFactorStates;
use App\Contracts\RandomSource;
use App\Contracts\SettingsReader;
use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\SecondFactor\SecondFactorType;
use App\Enums\SignIn\SignInFactor;
use App\Enums\SignIn\SignInSessionEnd;
use App\Models\People\Person;
use App\Models\SecondFactor\Authenticator;
use App\Models\SecondFactor\Passkey;
use App\Models\SecondFactor\PasskeyOwner;
use App\Models\SecondFactor\RecoveryCode;
use App\Models\SignIn\SignInSession;
use App\Services\IntegrationKeys\ResponsiblePerson;
use App\Support\ActedBy;
use App\Support\Api\StandardRefusals;
use App\Support\PublicId;
use App\Support\Refusal;
use App\Support\SecondFactor\FactorSetUp;
use App\Support\SecondFactor\NewAuthenticator;
use App\Support\SecondFactor\PasskeyCeremony;
use App\Support\SecondFactor\PasskeyOrigin;
use App\Support\SecondFactor\SecondFactorKeys;
use App\Support\Secrets\Keyring;
use App\Support\Settings\StoredSecret;
use App\Support\System\SystemSettings;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Database\ConnectionResolverInterface;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider;
use Laravel\Passkeys\Actions\DeletePasskey;
use Laravel\Passkeys\Exceptions\InvalidPasskeyException;
use Laravel\Passkeys\Support\WebAuthn;
use ParagonIE\ConstantTime\Base32;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Webauthn\Exception\WebauthnException;
use Webauthn\PublicKeyCredential;
use Webauthn\PublicKeyCredentialCreationOptions;

/**
 * A person's second factors (docs/design.md SEC-2, SEC-61, SEC-21, NTF-9, D117, D118, D170): the one place
 * one is set up, removed or reset, and the one answer to whether a person has one.
 *
 * - An authenticator app is set up in two steps: the secret is made and shown, and only once the person
 *   types a code their app made from it is it stored, encrypted through the keyring. Every code is
 *   checked by Fortify's `TwoFactorAuthenticationProvider` and is good once.
 * - A passkey or security key is registered through the passkeys library's actions: the options are made
 *   for the person, and the browser's answer is verified and stored as the part's own record. It belongs
 *   to the address of the request it was made in ({@see PasskeyOrigin}), a first-party frontend's or the
 *   server's own, and works only there; a person who has one anywhere has a second factor (R274).
 * - Each factor set up comes with a new set of recovery codes, shown that once and kept as fingerprints;
 *   the set it replaces stops working. When the last factor is removed its recovery codes go with it.
 * - A reset removes every factor and every recovery code of the person at once and ends every browser's
 *   sign-in session of theirs, so they sign in again and set up a new one; a person never resets their
 *   own (SEC-61).
 *
 * Each change runs in one transaction, joined to the caller's when one is open, needs somebody known to be
 * acting, and announces `secondFactor.setUp`, `secondFactor.removed` or `secondFactor.reset` inside it,
 * naming the person and, for one factor, its type. Every change takes the person's own named lock first,
 * released with its transaction, so two changes of one person's factors never read each other half done:
 * two removals at once never leave recovery codes with no factor, and a removal never takes the codes a
 * set-up beside it has just shown. Nothing logs or announces a secret or a code.
 *
 * A code typed to set up an app is counted and claimed as an answer to a check is ({@see WrongAnswers}),
 * before any transaction opens, so its set-up refuses to begin inside one.
 */
final readonly class SecondFactorService implements SecondFactorStates
{
    /** How many recovery codes come with a factor. */
    public const int RECOVERY_CODE_COUNT = 10;

    /** What a person with no second factor who asks for new recovery codes is told. */
    public const string NO_FACTOR_FOR_CODES = 'Recovery codes come with a second factor. Set one up first.';

    /** The characters a recovery code is made of: no two that look alike. */
    private const string RECOVERY_ALPHABET = '23456789abcdefghjkmnpqrstuvwxyz';

    /** How many characters a recovery code has, in groups of five. */
    private const int RECOVERY_LENGTH = 20;

    /** How many random bytes an authenticator app's secret has: 160 bits, as RFC 4226 advises. */
    private const int SECRET_BYTES = 20;

    /** The most characters the name of a factor has. */
    private const int NAME_MAX_LENGTH = 100;

    /** What a code's use is kept under in the cache, before the hash of the secret and the code. */
    private const string CODE_USED = 'secondFactor.codeUsed.';

    /** How long a change waits for another change of the same person's factors, in seconds. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /**
     * How long a code's use is kept, in seconds: longer than any code is accepted, which is its own time
     * step and the one either side of it.
     */
    private const int CODE_USED_SECONDS = 180;

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction every change runs in. Its default connection is asked at each call.
     * @param  Keyring  $keyring  Encrypts and decrypts the apps' secrets.
     * @param  RandomSource  $random  Each secret and recovery code.
     * @param  TwoFactorAuthenticationProvider  $codes  Fortify's checker of an app's codes.
     * @param  SecondFactorRegistrationOptions  $registrationOptions  The options for a new passkey.
     * @param  StorePasskeyForOrigin  $storePasskey  The library's check and store of a new passkey, for the request's address.
     * @param  DeletePasskey  $deletePasskey  The library's removal of a passkey.
     * @param  PasskeyCeremonies  $ceremonies  The registrations this server began.
     * @param  HookAnnouncer  $hooks  Announces each change.
     * @param  SignInSessionRepository  $sessions  Ends a reset person's sessions.
     * @param  SettingsReader  $settings  The organization's name, which an app shows beside the account.
     * @param  WrongAnswers  $wrong  Counts a wrong code against the person.
     * @param  ClockInterface  $clock  The time now.
     * @param  LoggerInterface  $log  The log.
     * @param  Repository  $cache  The cache every server process shares, which keeps each code used.
     * @param  NamedLock  $locks  The person's lock for a change.
     * @param  PasskeyOrigin  $address  The address of the request in hand, where a passkey works.
     * @param  ResponsiblePerson  $responsible  Whether a reset is of the resetter's own, or a key's maker's.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private Keyring $keyring,
        private RandomSource $random,
        private TwoFactorAuthenticationProvider $codes,
        private SecondFactorRegistrationOptions $registrationOptions,
        private StorePasskeyForOrigin $storePasskey,
        private DeletePasskey $deletePasskey,
        private PasskeyCeremonies $ceremonies,
        private HookAnnouncer $hooks,
        private SignInSessionRepository $sessions,
        private SettingsReader $settings,
        private WrongAnswers $wrong,
        private ClockInterface $clock,
        private LoggerInterface $log,
        private Repository $cache,
        private NamedLock $locks,
        private PasskeyOrigin $address,
        private ResponsiblePerson $responsible,
    ) {}

    /**
     * Whether the person has a second factor set up: an authenticator app, or a passkey or security key.
     * Recovery codes alone are not one.
     *
     * @param  Person  $person  The person.
     */
    #[\Override]
    public function isSetUp(Person $person): bool
    {
        return Authenticator::query()->where('person_id', $person->id)->exists()
            || Passkey::query()->where('person_id', $person->id)->exists();
    }

    /**
     * Which of some people have a second factor set up: an authenticator app, or a passkey or security
     * key, read in two statements.
     *
     * @param  list<Person>  $people  The people.
     * @return array<int, true> By the row keys of those who have one.
     */
    #[\Override]
    public function listSetUp(array $people): array
    {
        if ($people === []) {
            return [];
        }
        $keys = array_map(static fn (Person $person): int => $person->id, $people);
        $holders = [
            ...Authenticator::query()->whereIn('person_id', $keys)->distinct()->pluck('person_id')->all(),
            ...Passkey::query()->whereIn('person_id', $keys)->distinct()->pluck('person_id')->all(),
        ];

        return array_fill_keys(array_map(intval(...), $holders), true);
    }

    /**
     * The person's authenticator apps, the oldest first.
     *
     * @param  Person  $person  The person.
     * @return list<Authenticator>
     */
    public function authenticatorsOf(Person $person): array
    {
        return array_values(Authenticator::query()->where('person_id', $person->id)->orderBy('id')->get()->all());
    }

    /**
     * The person's passkeys and security keys, the oldest first, whatever address each belongs to.
     *
     * @param  Person  $person  The person.
     * @return list<Passkey>
     */
    public function passkeysOf(Person $person): array
    {
        return array_values(Passkey::query()->where('person_id', $person->id)->orderBy('id')->get()->all());
    }

    /**
     * The person's passkeys and security keys that belong to the address of the request in hand, the
     * oldest first: the ones a check there offers and accepts.
     *
     * @param  Person  $person  The person.
     * @return list<Passkey>
     */
    public function passkeysHere(Person $person): array
    {
        return array_values(Passkey::query()->where('person_id', $person->id)->where('origin', $this->address->origin())->orderBy('id')->get()->all());
    }

    /**
     * Whether a passkey is still on record: read in the caller's transaction, under the person's lock, it
     * says that no removal or reset took it away first.
     *
     * @param  Passkey  $passkey  One of a person's passkeys, as it was read.
     */
    public function holdsPasskey(Passkey $passkey): bool
    {
        return Passkey::query()->whereKey($passkey->id)->exists();
    }

    /**
     * Whether a passkey belongs to the address of the request in hand, and so works here. One that does
     * not still counts as a second factor and can be removed.
     *
     * @param  Passkey  $passkey  One of a person's passkeys.
     */
    public function worksHere(Passkey $passkey): bool
    {
        return $passkey->origin === $this->address->origin();
    }

    /**
     * How many of the person's recovery codes are still unused.
     *
     * @param  Person  $person  The person.
     */
    public function unusedRecoveryCodes(Person $person): int
    {
        return RecoveryCode::query()->where('person_id', $person->id)->whereNull('used_at')->count();
    }

    /**
     * One of the person's authenticator apps, by its id; null for an id of the wrong shape or one that
     * is not theirs.
     *
     * @param  Person  $person  The person.
     * @param  string  $publicId  The id as it arrived.
     */
    public function findAuthenticator(Person $person, string $publicId): ?Authenticator
    {
        return PublicId::fromText($publicId) instanceof PublicId
            ? Authenticator::query()->where('person_id', $person->id)->where('public_id', $publicId)->first()
            : null;
    }

    /**
     * One of the person's passkeys, by its id; null for an id of the wrong shape or one that is not theirs.
     *
     * @param  Person  $person  The person.
     * @param  string  $publicId  The id as it arrived.
     */
    public function findPasskey(Person $person, string $publicId): ?Passkey
    {
        return PublicId::fromText($publicId) instanceof PublicId
            ? Passkey::query()->where('person_id', $person->id)->where('public_id', $publicId)->first()
            : null;
    }

    /**
     * The secret of a new authenticator app for a person, and the address their app reads it from. Nothing
     * is stored.
     *
     * @param  Person  $person  The person, whose name the app shows beside the organization's.
     */
    public function newAuthenticator(Person $person): NewAuthenticator
    {
        $secret = Base32::encodeUpperUnpadded($this->random->bytes(self::SECRET_BYTES));
        $address = (string) $this->codes->qrCodeUrl($this->settings->text(SystemSettings::ORGANIZATION_NAME), $person->display_name, $secret);

        return new NewAuthenticator($secret, $address);
    }

    /**
     * Set up an authenticator app, once the person has typed a code it made from the secret.
     *
     * @param  Person  $person  The person.
     * @param  string  $name  What they call it.
     * @param  string  $secret  The secret {@see NewAuthenticator()} made.
     * @param  string  $code  The code the app shows now.
     * @param  ?SignInSession  $provenIn  The browser's sign-in session it is set up in, where the code is
     *                                    recorded as proven in the same transaction; none from a fixture.
     * @param  ?bool  $hadSecondFactor  Whether the person had a second factor when the set-up began, its
     *                                  reauthentication given then; null where no reauthentication was asked, from a fixture.
     * @return FactorSetUp|Refusal A refusal with code `invalidArgument` naming `name` for an empty or too long
     *                             name, `secret` for one this server would not have made, or `code` for
     *                             a wrong code or one used already; `overLimit`, with the time left,
     *                             while a wait runs after too many wrong answers; `reauthenticationNeeded` for a
     *                             set-up begun with no second factor, on the password alone, when the
     *                             person has one now, read under their lock (SEC-59).
     *
     * @throws \LogicException When a transaction is open.
     */
    public function setUpAuthenticator(Person $person, string $name, #[\SensitiveParameter] string $secret, #[\SensitiveParameter] string $code, ?SignInSession $provenIn = null, ?bool $hadSecondFactor = null): FactorSetUp|Refusal
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > self::NAME_MAX_LENGTH) {
            return StandardRefusals::invalidArgument(['name' => 'A name of 1 to '.self::NAME_MAX_LENGTH.' characters.']);
        }
        if (preg_match('/^[A-Z2-7]{32}$/', $secret) !== 1) {
            return StandardRefusals::invalidArgument(['secret' => 'The secret this server created for the app.']);
        }
        $guess = $this->wrong->guess($person, $provenIn);
        if ($guess instanceof Refusal) {
            return $guess;
        }
        $code = (string) preg_replace('/\s+/', '', $code);
        if (preg_match('/^[0-9]{6}$/', $code) !== 1 || ! $this->accepts($secret, $code)) {
            return self::wrongAnswer('code', 'That code is not right. Type the code your app shows now.');
        }
        $this->wrong->right($guess);

        return $this->connections->connection()->transaction(function () use ($person, $name, $secret, $provenIn, $hadSecondFactor): FactorSetUp|Refusal {
            $this->lock($person->id);
            if ($hadSecondFactor === false && $this->isSetUp($person)) {
                return self::reauthenticationNoLongerCounts();
            }
            $authenticator = new Authenticator([
                'person_id' => $person->id,
                'name' => $name,
                'encrypted_secret' => $this->keyring->encrypt(SecondFactorKeys::authenticatorSecrets(), $secret),
            ]);
            $authenticator->save();
            if ($provenIn !== null) {
                $this->sessions->verifyFactor($provenIn, SignInFactor::AuthenticatorCode);
            }

            return $this->setUp($person, SecondFactorType::AuthenticatorCode, $authenticator->publicId());
        });
    }

    /**
     * Begin registering a passkey or security key for a person: the options the browser hands their
     * authenticator, which leave out the ones they have registered already.
     *
     * @param  Person  $person  The person.
     */
    public function beginPasskey(Person $person): PasskeyCeremony
    {
        return $this->ceremonies->begin(($this->registrationOptions)($this->ownerOf($person)), $person);
    }

    /**
     * Register the passkey or security key the browser made for options {@see beginPasskey()} gave.
     *
     * @param  Person  $person  The person.
     * @param  string  $name  What they call it.
     * @param  string  $ceremony  What the server kept of the options.
     * @param  string  $answer  The browser's public-key credential, as JSON.
     * @param  ?SignInSession  $provenIn  The browser's sign-in session it is registered in, where the key is
     *                                    recorded as proven in the same transaction; none from a fixture.
     * @param  ?bool  $hadSecondFactor  Whether the person had a second factor when the registration began,
     *                                  its reauthentication given then; null where no reauthentication was asked, from a fixture.
     * @return FactorSetUp|Refusal A refusal with code `invalidArgument` naming `name` for an empty or too long
     *                             name, or `passkey` for options this server did not give, used already or
     *                             past their time or begun for another person, an answer that does
     *                             not verify, or a credential registered already; `reauthenticationNeeded` for
     *                             a registration begun with no second factor, on the password alone, when
     *                             the person has one now, read under their lock (SEC-59).
     *
     * @throws \LogicException When a transaction is open, since the options' use is claimed before it.
     */
    public function registerPasskey(Person $person, string $name, string $ceremony, #[\SensitiveParameter] string $answer, ?SignInSession $provenIn = null, ?bool $hadSecondFactor = null): FactorSetUp|Refusal
    {
        $name = trim($name);
        if ($name === '' || mb_strlen($name) > self::NAME_MAX_LENGTH) {
            return StandardRefusals::invalidArgument(['name' => 'A name of 1 to '.self::NAME_MAX_LENGTH.' characters.']);
        }
        $options = $this->ceremonies->take($ceremony, PublicKeyCredentialCreationOptions::class, $person);
        $credential = $options === null ? null : self::credentialOf($answer);
        if ($options === null || $credential === null) {
            return self::wrongAnswer('passkey', 'That did not work. Try registering the passkey again.');
        }
        try {
            return $this->connections->connection()->transaction(function () use ($person, $name, $credential, $options, $answer, $provenIn, $hadSecondFactor): FactorSetUp|Refusal {
                $this->lock($person->id);
                if ($hadSecondFactor === false && $this->isSetUp($person)) {
                    return self::reauthenticationNoLongerCounts();
                }
                $passkey = $this->storePasskey->store($this->ownerOf($person), $name, $credential, $options, self::discoverableOf($answer));
                if (! $passkey instanceof Passkey) {
                    throw new \LogicException('The passkeys library stores a passkey as this part\'s own model.');
                }
                if ($provenIn !== null) {
                    $this->sessions->verifyFactor($provenIn, SignInFactor::PasskeyOrSecurityKey);
                }

                return $this->setUp($person, SecondFactorType::PasskeyOrSecurityKey, $passkey->publicId());
            });
        } catch (InvalidPasskeyException|WebauthnException) {
            return self::wrongAnswer('passkey', 'That did not work. Try registering the passkey again.');
        }
    }

    /**
     * Remove one authenticator app. Its row is read again under the person's lock, so one removed by
     * another request meanwhile is removed once: the second writes no entry and announces nothing.
     *
     * @param  Authenticator  $authenticator  One of the person's.
     */
    public function removeAuthenticator(Authenticator $authenticator): void
    {
        $this->connections->connection()->transaction(function () use ($authenticator): void {
            $this->lock($authenticator->person_id);
            $still = Authenticator::query()->whereKey($authenticator->id)->lockForUpdate()->first();
            if ($still === null) {
                return;
            }
            $still->delete();
            $this->removed($still->person_id, SecondFactorType::AuthenticatorCode);
        });
    }

    /**
     * Remove one passkey or security key, through the library's action. Its row is read again under the
     * person's lock, as {@see removeAuthenticator()} reads an app's.
     *
     * @param  Passkey  $passkey  One of the person's.
     */
    public function removePasskey(Passkey $passkey): void
    {
        $this->connections->connection()->transaction(function () use ($passkey): void {
            $this->lock($passkey->person_id);
            $still = Passkey::query()->whereKey($passkey->id)->lockForUpdate()->first();
            if ($still === null) {
                return;
            }
            ($this->deletePasskey)($this->ownerOf($this->personOf($still->person_id)), $still);
            $this->removed($still->person_id, SecondFactorType::PasskeyOrSecurityKey);
        });
    }

    /**
     * Give the person a new set of recovery codes, in place of the set they had.
     *
     * @param  Person  $person  A person with a second factor set up.
     * @return list<string> The codes, as they are shown, this once.
     *
     * @throws \LogicException For a person with no second factor, for whom a recovery code recovers nothing.
     */
    public function newRecoveryCodes(Person $person): array
    {
        return $this->connections->connection()->transaction(function () use ($person): array {
            $this->lock($person->id);
            if (! $this->isSetUp($person)) {
                throw new \LogicException('Recovery codes are given only to a person with a second factor.');
            }

            return $this->replaceRecoveryCodes($person);
        });
    }

    /**
     * Give the person a new set of recovery codes, in place of the set they had, where they have a second
     * factor: the answer to a person asking for new codes for themselves, which may come with none.
     *
     * @param  Person  $person  The person.
     * @return list<string>|Refusal The codes, as they are shown, this once; a refusal with code
     *                              `noSecondFactor` for a person with no second factor, read under their
     *                              lock, for whom a recovery code recovers nothing.
     */
    public function ownRecoveryCodes(Person $person): array|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($person): array|Refusal {
            $this->lock($person->id);

            return $this->recoveryCodesRefusal($person) ?? $this->replaceRecoveryCodes($person);
        });
    }

    /**
     * Why the person may not be given recovery codes, the one rule of it: a person with no second factor
     * is given none, since a recovery code recovers nothing for them. Read under the person's lock by
     * {@see ownRecoveryCodes()}, and before a reauthentication is asked by a page that would ask it for nothing.
     *
     * @param  Person  $person  The person.
     * @return ?Refusal A refusal with code `noSecondFactor` for a person with no second factor; null for one who has one.
     */
    public function recoveryCodesRefusal(Person $person): ?Refusal
    {
        return $this->isSetUp($person) ? null : new Refusal(
            RefusalCode::NoSecondFactor,
            self::NO_FACTOR_FOR_CODES,
            'Recovery codes are given only to a person with an authenticator app, passkey or security key (SEC-2).',
        );
    }

    /**
     * Reset a person's lost second factor, at once (SEC-61): every factor and recovery code of theirs is
     * removed and every browser's sign-in session of theirs ends.
     *
     * @param  Person  $person  The person whose factor is reset.
     * @param  ActedBy  $by  Who resets it: a person, or an integration key, which acts within its maker's
     *                       authority.
     * @return true|Refusal A refusal with code `ownSecondFactor` when the two are one person, or the person
     *                      is the maker of the key that resets it, or
     *                      `noSecondFactor` when the person has none set up, read under the person's lock,
     *                      so the second of two resets at once ends and announces nothing.
     */
    public function reset(Person $person, ActedBy $by): true|Refusal
    {
        if ($this->responsible->is($by, $person->id)) {
            return new Refusal(
                RefusalCode::OwnSecondFactor,
                'You cannot reset your own second factor. Another admin does it.',
                'A person does not reset their own second factor (SEC-61).',
            );
        }

        return $this->connections->connection()->transaction(function () use ($person): true|Refusal {
            $this->lock($person->id);
            if (! $this->isSetUp($person)) {
                return new Refusal(
                    RefusalCode::NoSecondFactor,
                    'This person has no second factor set up, so there is nothing to reset.',
                    'The person has no authenticator app, passkey or security key (SEC-61).',
                );
            }
            $this->removeEverything($person);

            return true;
        });
    }

    /**
     * Reset a person's second factor from the server's command line, as `mh admin add` restores a system
     * admin who lost theirs (SEC-61, OPS-31): the same removals, session ends and hook as {@see reset()},
     * written as the command line for the person it names, in one transaction joined to the caller's.
     * A person with no second factor has nothing reset.
     *
     * @param  Person  $person  The person.
     * @return bool Whether anything was reset.
     */
    public function resetFromCommandLine(Person $person): bool
    {
        return $this->connections->connection()->transaction(function () use ($person): bool {
            $this->lock($person->id);
            if (! $this->isSetUp($person)) {
                return false;
            }
            $this->removeEverything($person);

            return true;
        });
    }

    /**
     * Remove every factor and recovery code of a person, end every browser's session of theirs and
     * announce the reset, inside the caller's transaction, which holds the person's lock.
     *
     * @param  Person  $person  The person.
     */
    private function removeEverything(Person $person): void
    {
        foreach (Authenticator::query()->where('person_id', $person->id)->orderBy('id')->lockForUpdate()->get() as $authenticator) {
            $authenticator->delete();
        }
        $owner = $this->ownerOf($person);
        foreach (Passkey::query()->where('person_id', $person->id)->orderBy('id')->lockForUpdate()->get() as $passkey) {
            ($this->deletePasskey)($owner, $passkey);
        }
        $this->removeRecoveryCodes($person->id);
        $ended = $this->sessions->endPersonBrowserSessions($person, SignInSessionEnd::SecondFactorReset);
        $this->hooks->announce(HookName::SecondFactorReset, ['personId' => $person->public_id]);
        $this->log->info('Second factor reset', ['personId' => $person->public_id, 'sessionsEnded' => $ended]);
    }

    /**
     * Check an authenticator code against the person's apps, each code good once, and record on the app
     * that accepted it when it was used: the moment of the clock, written under its row's lock after the
     * code is claimed, in a transaction of its own, and skipped where the app was removed meanwhile. A
     * wrong code writes nothing and is not counted here: the caller counts it.
     *
     * @param  Person  $person  The person.
     * @param  string  $code  Six digits.
     */
    public function codeMatches(Person $person, #[\SensitiveParameter] string $code): bool
    {
        foreach ($this->authenticatorsOf($person) as $authenticator) {
            if ($this->accepts($this->keyring->decrypt(SecondFactorKeys::authenticatorSecrets(), $authenticator->encrypted_secret), $code)) {
                $this->connections->connection()->transaction(function () use ($authenticator): void {
                    $still = Authenticator::query()->whereKey($authenticator->id)->lockForUpdate()->first();
                    if ($still === null) {
                        return;
                    }
                    $still->last_used_at = CarbonImmutable::instance($this->clock->now())->utc();
                    $still->save();
                });

                return true;
            }
        }

        return false;
    }

    /**
     * Use up one of the person's recovery codes, if it is one of theirs and unused and they still have a
     * second factor set up: recovery codes left behind with no factor recover nothing.
     *
     * @param  Person  $person  The person.
     * @param  string  $code  The code as typed.
     */
    public function useRecoveryCode(Person $person, #[\SensitiveParameter] string $code): bool
    {
        $fingerprint = self::fingerprint($code);

        return $this->connections->connection()->transaction(function () use ($person, $fingerprint): bool {
            if (! $this->isSetUp($person)) {
                return false;
            }
            $stored = RecoveryCode::query()->where('person_id', $person->id)->where('fingerprint', $fingerprint)->whereNull('used_at')->lockForUpdate()->first();
            if ($stored === null) {
                return false;
            }
            $stored->used_at = CarbonImmutable::instance($this->clock->now())->utc();
            $stored->save();

            return true;
        });
    }

    /**
     * The person a passkey ceremony is about, as the library sees its owner.
     *
     * @param  Person  $person  The person.
     */
    public function ownerOf(Person $person): PasskeyOwner
    {
        return PasskeyOwner::of($person, $this->keyring->derivedKey(SecondFactorKeys::passkeyHandles()));
    }

    /**
     * The authenticator apps whose secrets are under keys other than the current ones, in row order, read
     * a chunk of rows at a time with their id and secret alone, so no number of apps is held at once.
     *
     * @return \Generator<int, StoredSecret> Each by the authenticator's public id.
     */
    public function secretsUnderOldKeys(): \Generator
    {
        foreach (Authenticator::query()->select(['id', 'public_id', 'encrypted_secret'])->lazyById() as $authenticator) {
            if ($this->keyring->needsReencryption(SecondFactorKeys::authenticatorSecrets(), $authenticator->encrypted_secret)) {
                yield new StoredSecret($authenticator->public_id, StoredSecret::keysOf($authenticator->encrypted_secret));
            }
        }
    }

    /**
     * Encrypt one app's secret again under the current keys, read fresh under its row's lock. The caller
     * is inside a transaction, with its actor set.
     *
     * @param  string  $publicId  The authenticator's id.
     * @return bool Whether it was encrypted again; false when it is gone or already under the current keys.
     *
     * @throws \RuntimeException When it does not decrypt with the keys this process holds.
     */
    public function reencryptSecret(string $publicId): bool
    {
        $authenticator = Authenticator::query()->where('public_id', $publicId)->lockForUpdate()->first();
        $purpose = SecondFactorKeys::authenticatorSecrets();
        if ($authenticator === null || ! $this->keyring->needsReencryption($purpose, $authenticator->encrypted_secret)) {
            return false;
        }
        $authenticator->encrypted_secret = $this->keyring->encrypt($purpose, $this->keyring->decrypt($purpose, $authenticator->encrypted_secret));
        $authenticator->save();

        return true;
    }

    /**
     * Whether an app's code is right and has not been accepted before, and if so, use it up: the code is
     * claimed for its app's secret, once, in the cache every server process shares, which is the one
     * guard against a code used twice. The claim is never made inside a transaction, whose rollback would
     * take it along.
     *
     * @param  string  $secret  The app's secret.
     * @param  string  $code  Six digits.
     */
    private function accepts(#[\SensitiveParameter] string $secret, #[\SensitiveParameter] string $code): bool
    {
        return $this->codes->verify($secret, $code)
            && $this->cache->add(self::CODE_USED.hash('sha256', $secret.'|'.$code), true, self::CODE_USED_SECONDS);
    }

    /**
     * Take the person's lock on their factors inside the caller's transaction, so what the caller reads of
     * them under it is not changed by a set-up, a removal or a reset before the transaction ends: the
     * finish of a sign-in reads whether the person still has a second factor under it.
     *
     * @param  Person  $person  The person.
     *
     * @throws \RuntimeException When another change of theirs holds it for longer than the wait.
     * @throws \LogicException Outside a transaction.
     */
    public function lockFor(Person $person): void
    {
        if ($this->connections->connection()->transactionLevel() === 0) {
            throw new \LogicException('The person\'s lock on their factors is taken inside a transaction.');
        }
        $this->lock($person->id);
    }

    /**
     * Take the locks of both people of a merge, the lower row key first, inside the merge's transaction.
     *
     * @param  Person  $kept  The person kept.
     * @param  Person  $merged  The person merged.
     */
    public function lockForMerge(Person $kept, Person $merged): void
    {
        foreach ([min($kept->id, $merged->id), max($kept->id, $merged->id)] as $personKey) {
            $this->lock($personKey);
        }
    }

    /**
     * Remove one of a person's passkeys through the library's action, inside the caller's transaction,
     * with no hook: a merge removes the passkeys of the sign-in it does not keep.
     *
     * @param  Person  $person  The person.
     * @param  Passkey  $passkey  One of theirs.
     */
    public function deletePasskeyOf(Person $person, Passkey $passkey): void
    {
        ($this->deletePasskey)($this->ownerOf($person), $passkey);
    }

    /**
     * The refusal of a set-up begun on the password alone, for a person who has a second factor now: the
     * reauthentication it began with no longer counts, and the second factor is given first.
     */
    private static function reauthenticationNoLongerCounts(): Refusal
    {
        return new Refusal(
            RefusalCode::ReauthenticationNeeded,
            'You have a second factor now. Verify it first, then set this one up again.',
            'The set-up began on a password alone, and the person has set up a second factor since.',
        );
    }

    /**
     * Take the person's lock for a change of their factors, until the transaction ends.
     *
     * @param  int  $personKey  The person's row key.
     *
     * @throws \RuntimeException When another change of theirs holds it for longer than the wait.
     */
    private function lock(int $personKey): void
    {
        if (! $this->locks->acquireForTransaction('secondFactor.person.'.$personKey, self::LOCK_WAIT_SECONDS)) {
            throw new \RuntimeException('Another change of this person\'s second factors is still being made.');
        }
    }

    /**
     * What follows a factor being stored, in its transaction: a new set of recovery codes and the hook.
     *
     * @param  Person  $person  The person.
     * @param  SecondFactorType  $type  The type set up.
     * @param  PublicId  $id  Its record's id.
     */
    private function setUp(Person $person, SecondFactorType $type, PublicId $id): FactorSetUp
    {
        $codes = $this->replaceRecoveryCodes($person);
        $this->hooks->announce(HookName::SecondFactorSetUp, ['personId' => $person->public_id, 'factor' => $type->value]);
        $this->log->info('Second factor set up', ['personId' => $person->public_id, 'factor' => $type->value]);

        return new FactorSetUp($type, $id, $codes);
    }

    /**
     * What follows a factor being removed, in its transaction: the person's recovery codes go when no
     * factor is left, and the hook.
     *
     * @param  int  $personKey  The person's row key.
     * @param  SecondFactorType  $type  The type removed.
     */
    private function removed(int $personKey, SecondFactorType $type): void
    {
        $person = $this->personOf($personKey);
        if (! $this->isSetUp($person)) {
            $this->removeRecoveryCodes($person->id);
        }
        $this->hooks->announce(HookName::SecondFactorRemoved, ['personId' => $person->public_id, 'factor' => $type->value]);
        $this->log->info('Second factor removed', ['personId' => $person->public_id, 'factor' => $type->value]);
    }

    /**
     * Remove the person's recovery codes and make a new set, inside the caller's transaction.
     *
     * @param  Person  $person  The person.
     * @return list<string> The new codes, as they are shown.
     */
    private function replaceRecoveryCodes(Person $person): array
    {
        $this->removeRecoveryCodes($person->id);
        $codes = [];
        for ($made = 0; $made < self::RECOVERY_CODE_COUNT; $made++) {
            $code = $this->recoveryCode();
            (new RecoveryCode(['person_id' => $person->id, 'fingerprint' => self::fingerprint($code), 'used_at' => null]))->save();
            $codes[] = $code;
        }

        return $codes;
    }

    /**
     * Remove every recovery code of a person, inside the caller's transaction.
     *
     * @param  int  $personKey  The person's row key.
     */
    private function removeRecoveryCodes(int $personKey): void
    {
        foreach (RecoveryCode::query()->where('person_id', $personKey)->orderBy('id')->lockForUpdate()->get() as $code) {
            $code->delete();
        }
    }

    /**
     * One new recovery code, as it is shown: four groups of five characters.
     */
    private function recoveryCode(): string
    {
        $characters = '';
        for ($i = 0; $i < self::RECOVERY_LENGTH; $i++) {
            $characters .= self::RECOVERY_ALPHABET[$this->random->integer(0, strlen(self::RECOVERY_ALPHABET) - 1)];
        }

        return implode('-', str_split($characters, 5));
    }

    /**
     * The person of a row key.
     *
     * @param  int  $personKey  The row key.
     *
     * @throws \LogicException When no such person is on record.
     */
    private function personOf(int $personKey): Person
    {
        return Person::query()->whereKey($personKey)->first() ?? throw new \LogicException('A second factor belongs to a person on record.');
    }

    /**
     * The fingerprint a recovery code is kept as: spaces, dashes and case taken out, then SHA-256.
     *
     * @param  string  $code  The code as typed.
     */
    public static function fingerprint(#[\SensitiveParameter] string $code): string
    {
        return hash('sha256', (string) preg_replace('/[^0-9a-z]/', '', strtolower($code)));
    }

    /**
     * A browser's public-key credential, read from its JSON; null when it is not one.
     *
     * @param  string  $answer  The JSON.
     */
    public static function credentialOf(#[\SensitiveParameter] string $answer): ?PublicKeyCredential
    {
        try {
            return WebAuthn::fromJson($answer, PublicKeyCredential::class);
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Whether a browser's answer to registration options says its credential is discoverable, by the
     * `credProps` extension's `rk` (W3C Web Authentication, level 3, section 10.1.3); null where it does
     * not say, as a browser that does not know the extension leaves it out.
     *
     * @param  string  $answer  The browser's public-key credential, as JSON.
     */
    public static function discoverableOf(#[\SensitiveParameter] string $answer): ?bool
    {
        $read = json_decode($answer, true);
        $results = is_array($read) && is_array($read['clientExtensionResults'] ?? null) ? $read['clientExtensionResults'] : [];
        $properties = is_array($results['credProps'] ?? null) ? $results['credProps'] : [];

        return is_bool($properties['rk'] ?? null) ? $properties['rk'] : null;
    }

    /**
     * The refusal for a wrong answer to a check, naming what was wrong.
     *
     * @param  string  $field  What was answered: `code`, `passkey` or `recoveryCode`.
     * @param  string  $message  What the person is told.
     */
    public static function wrongAnswer(string $field, string $message): Refusal
    {
        return StandardRefusals::invalidArgument([$field => $message], 'The answer is not right, or not right any more.');
    }
}
