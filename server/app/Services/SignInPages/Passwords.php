<?php

declare(strict_types=1);

namespace App\Services\SignInPages;

use App\Contracts\People\SecondFactorStates;
use App\Contracts\People\SignInAddressRepository;
use App\Contracts\SettingsReader;
use App\Contracts\SignInPages\BreachedPasswords;
use App\Contracts\SignInPages\RecoveryStamps;
use App\Enums\SignInPages\PasswordCheck;
use App\Models\People\Person;
use App\Models\SignInPages\Password;
use App\Support\SignInPages\SampleAdmin;
use App\Support\SignInPages\SignInPagesSettings;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Clock\ClockInterface;

/**
 * People's passwords (docs/design.md SEC-20, SEC-16, R28): the one place a password is set and checked,
 * through Laravel's hasher, which is Argon2id.
 *
 * A check does the same work whether or not the person is known and has a password: where there is no
 * hash to check against, the password is checked against a stand-in hash made with the same method and
 * parameters, and the answer is no. So the time of an answer does not tell who is on file. A password
 * has a least length, a setting, shorter where the person has a second factor, and no rule about types
 * of character; one that is too long to be a password is refused too, and so is one chosen that is
 * known to have been breached ({@see BreachedPasswords}), which is asked only of a password chosen,
 * never of one typed to sign in. A password checked and found
 * right whose hash the hasher's parameters have since outgrown is hashed again, which is not setting it:
 * when a password was last set (`updated_at`) is what a browser is known by ({@see RecoveryStamps}), and
 * only a person sets one. A password can be forgotten, so that it signs nobody in until a new one is set
 * from an emailed link.
 *
 * The least length is asked again at every check, for the person as they are now (R99): a right
 * password shorter than it is answered {@see PasswordCheck::TooShort}, which signs nobody in and proves
 * nothing, so raising a length, or removing the second factor a shorter length was chosen beside, never
 * leaves a short password as somebody's only factor. The sample admins of a developer's machine are the
 * one exception there, as {@see SampleAdmin} decides, and anywhere else their sample passwords are
 * answered too short whatever their length, so a database that holds the samples opens nothing by them.
 *
 * A temporary password an admin set is kept as any password is, in place of the person's, with the moment
 * it ends (SEC-69). It is right only where the caller takes one, as signing in does, and only until it
 * ends: everywhere else, and once it has ended, it is answered as a wrong password, after the same work.
 * Setting the person's own password ends it.
 */
final readonly class Passwords
{
    /**
     * A hash of a random value nobody kept, made with the hasher's method and parameters, checked when
     * there is no password to check against. It opens nothing: no password is stored as it.
     */
    private const string STAND_IN_HASH = '$argon2id$v=19$m=65536,t=4,p=1$MDM0VEVaRWVZTUNDeGF6Lw$rgvJ1N+8ATP2Yum1eXxGTznZdLFdy/GOkHooC5RIz0U';

    /** The most characters a password may have. */
    public const int GREATEST_LENGTH = 1000;

    /** The length the pages suggest, where the least length asks for less (docs/design.md SEC-20, D191). */
    public const int SUGGESTED_LENGTH = 15;

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction a change runs in. Its default connection is asked at each call.
     * @param  Hasher  $hasher  Laravel's hasher.
     * @param  SettingsReader  $settings  The least lengths.
     * @param  SecondFactorStates  $secondFactors  Whether the person has a second factor.
     * @param  SignInAddressRepository  $signInAddresses  The person's sign-in address, for the sample admins.
     * @param  SampleAdmin  $sampleAdmin  Whether a short password is a sample admin's on a developer's machine, and whether a sample password is refused here.
     * @param  BreachedPasswords  $breached  Whether a password chosen is known to have been breached.
     * @param  ClockInterface  $clock  Whether a temporary password has ended.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private Hasher $hasher,
        private SettingsReader $settings,
        private SecondFactorStates $secondFactors,
        private SignInAddressRepository $signInAddresses,
        private SampleAdmin $sampleAdmin,
        private BreachedPasswords $breached,
        private ClockInterface $clock,
    ) {}

    /**
     * What a password typed is for a person.
     *
     * @param  ?Person  $person  The person the address named; null when it named nobody.
     * @param  string  $password  The password typed.
     * @param  bool  $takesTemporary  Whether a temporary password an admin set is answered as one, as signing
     *                                in takes it; otherwise it is answered as a wrong password.
     * @return PasswordCheck Wrong for nobody, a person with no password, or a wrong one, each after the
     *                       same work, and for a temporary password that has ended or that the caller does
     *                       not take; temporary for one that stands, where the caller takes it; too short for
     *                       the person's own that is shorter than their least length now, or that is a
     *                       sample admin's sample password where the short sign-in is not offered.
     */
    public function check(?Person $person, #[\SensitiveParameter] string $password, bool $takesTemporary = false): PasswordCheck
    {
        $stored = $person === null ? null : Password::query()->where('person_id', $person->id)->first();
        $right = $this->hasher->check($password, $stored->hash ?? self::STAND_IN_HASH);
        if (! $right || $stored === null) {
            return PasswordCheck::Wrong;
        }
        if ($stored->temporary_until !== null) {
            return $takesTemporary && $stored->temporary_until->isAfter($this->clock->now()) ? PasswordCheck::Temporary : PasswordCheck::Wrong;
        }
        $address = $this->signInAddresses->findForPerson($person)?->value;
        if ($this->sampleAdmin->refusesSamplePassword($address, $password)
            || (mb_strlen($password) < $this->minPasswordLength($person) && ! $this->sampleAdmin->mayKeepShortPassword($address))) {
            return PasswordCheck::TooShort;
        }
        if ($this->hasher->needsRehash($stored->hash)) {
            $this->rehash($stored, $password);
        }

        return PasswordCheck::Right;
    }

    /**
     * Whether a password is the one stored for the person, long enough or not: what the sample data asks
     * before it sets one. It is never what signs a person in or proves them, which is {@see check()}.
     *
     * @param  ?Person  $person  The person the address named; null when it named nobody.
     * @param  string  $password  The password typed.
     */
    public function matches(?Person $person, #[\SensitiveParameter] string $password): bool
    {
        return $this->check($person, $password) !== PasswordCheck::Wrong;
    }

    /**
     * Whether the person has a password.
     *
     * @param  Person  $person  The person.
     */
    public function has(Person $person): bool
    {
        return Password::query()->where('person_id', $person->id)->exists();
    }

    /**
     * Whether the person has a password they chose: one that is not a temporary password an admin set
     * (SEC-69), what ends an import's charge of their details (MIG-25).
     *
     * @param  Person  $person  The person.
     */
    public function hasChosen(Person $person): bool
    {
        return Password::query()->where('person_id', $person->id)->whereNull('temporary_until')->exists();
    }

    /**
     * Whether the person has set up a way to sign in: a password, or a second factor, on record. A sign-in
     * address that is not confirmed does not say they have not: a person who changed theirs holds the new
     * one unconfirmed and still signs in.
     *
     * @param  Person  $person  The person.
     */
    public function hasSetUpSignIn(Person $person): bool
    {
        return $this->has($person) || $this->secondFactors->isSetUp($person);
    }

    /**
     * Which of some people have a password, in one read.
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @return array<int, true> By the row keys of those who have one.
     */
    public function holdersAmong(array $personKeys): array
    {
        if ($personKeys === []) {
            return [];
        }

        return array_fill_keys(array_map(static fn (mixed $key): int => (int) $key, Password::query()->whereIn('person_id', $personKeys)->distinct()->pluck('person_id')->all()), true);
    }

    /**
     * Which of some people have a password they chose, in one read ({@see hasChosen()}).
     *
     * @param  list<int>  $personKeys  The people's row keys.
     * @return array<int, true> By the row keys of those who have one.
     */
    public function choosersAmong(array $personKeys): array
    {
        if ($personKeys === []) {
            return [];
        }

        return array_fill_keys(array_map(static fn (mixed $key): int => (int) $key, Password::query()->whereIn('person_id', $personKeys)->whereNull('temporary_until')->distinct()->pluck('person_id')->all()), true);
    }

    /**
     * What is wrong with a password the person chose; null when nothing is.
     *
     * @param  Person  $person  The person.
     * @param  string  $password  The password chosen.
     * @return ?string The reason, for the person.
     */
    public function refusalOf(Person $person, #[\SensitiveParameter] string $password): ?string
    {
        $least = $this->minPasswordLength($person);
        $length = mb_strlen($password);
        if ($length < $least) {
            return "A password has at least {$least} characters. Any characters will do: a few words make a good one.";
        }
        if ($length > self::GREATEST_LENGTH) {
            return 'A password has at most '.self::GREATEST_LENGTH.' characters.';
        }
        $stored = Password::query()->where('person_id', $person->id)->first();
        if ($stored?->temporary_until !== null && $this->hasher->check($password, $stored->hash)) {
            return 'Choose a password of your own. The admin who set the temporary one knows it.';
        }
        if ($this->breached->isKnownBreached($password)) {
            return 'That password is on a list of passwords that have been made public, so it would be easy to guess. Choose another.';
        }

        return null;
    }

    /**
     * The least length of the person's password.
     *
     * @param  Person  $person  The person.
     */
    public function minPasswordLength(Person $person): int
    {
        return $this->settings->integer($this->secondFactors->isSetUp($person)
            ? SignInPagesSettings::PASSWORD_LEAST_LENGTH_WITH_SECOND_FACTOR
            : SignInPagesSettings::PASSWORD_LEAST_LENGTH);
    }

    /**
     * The length the pages suggest for the person's password; null where the least length already asks
     * as much.
     *
     * @param  Person  $person  The person.
     */
    public function suggestedPasswordLength(Person $person): ?int
    {
        return $this->minPasswordLength($person) < self::SUGGESTED_LENGTH ? self::SUGGESTED_LENGTH : null;
    }

    /**
     * Forget the person's password, so that nothing typed signs them in or proves them until a new one is
     * set from an emailed link: what an undo of a moved sign-in address does to the password whoever
     * moved it may have chosen (MEM-21, R241). In the caller's transaction, through the audit path.
     *
     * @param  Person  $person  The person.
     * @return bool Whether there was one.
     */
    public function forget(Person $person): bool
    {
        return $this->connections->connection()->transaction(static function () use ($person): bool {
            $stored = Password::query()->where('person_id', $person->id)->lockForUpdate()->first();
            $stored?->delete();

            return $stored !== null;
        });
    }

    /**
     * Hash a right password again under the hasher's present parameters, leaving when it was set as it
     * was.
     *
     * @param  Password  $stored  The stored password, just checked.
     * @param  string  $password  The password, found right.
     */
    private function rehash(Password $stored, #[\SensitiveParameter] string $password): void
    {
        $hash = $this->hasher->make($password);
        $this->connections->connection()->transaction(static function () use ($stored, $hash): void {
            $stored->hash = $hash;
            $stored->timestamps = false;
            $stored->save();
            $stored->timestamps = true;
        });
    }

    /**
     * Set the person's password, in place of any they had, in one transaction joined to the caller's.
     *
     * @param  Person  $person  The person.
     * @param  string  $password  The password, which {@see refusalOf()} found nothing wrong with.
     */
    public function set(Person $person, #[\SensitiveParameter] string $password): Password
    {
        $hash = $this->hasher->make($password);

        return $this->connections->connection()->transaction(static function () use ($person, $hash): Password {
            $stored = Password::query()->where('person_id', $person->id)->lockForUpdate()->first() ?? new Password(['person_id' => $person->id]);
            $stored->hash = $hash;
            $stored->temporary_until = null;
            $stored->save();

            return $stored;
        });
    }

    /**
     * Set a temporary password an admin gave the person, in place of any password they had, with the moment
     * it ends (SEC-69), in one transaction joined to the caller's.
     *
     * @param  Person  $person  The person.
     * @param  string  $password  The password the server made.
     * @param  CarbonImmutable  $until  When it ends.
     */
    public function setTemporary(Person $person, #[\SensitiveParameter] string $password, CarbonImmutable $until): Password
    {
        $hash = $this->hasher->make($password);

        return $this->connections->connection()->transaction(static function () use ($person, $hash, $until): Password {
            $stored = Password::query()->where('person_id', $person->id)->lockForUpdate()->first() ?? new Password(['person_id' => $person->id]);
            $stored->hash = $hash;
            $stored->temporary_until = $until->utc();
            $stored->save();

            return $stored;
        });
    }
}
