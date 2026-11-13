<?php

declare(strict_types=1);

namespace App\Services\SignInPages;

use App\Contracts\People\SecondFactorStates;
use App\Contracts\SettingsReader;
use App\Models\People\Person;
use App\Models\SignInPages\Password;
use App\Support\SignInPages\SignInPagesSettings;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Database\ConnectionInterface;

/**
 * People's passwords (docs/design.md SEC-20, SEC-16, R28): the one place a password is set and checked,
 * through Laravel's hasher, which is Argon2id.
 *
 * A check does the same work whether or not the person is known and has a password: where there is no
 * hash to check against, the password is checked against a stand-in hash made with the same method and
 * parameters, and the answer is no. So the time of an answer does not tell who is on file. A password
 * has a least length, a setting, shorter where the person has a second factor, and no rule about kinds
 * of character; one that is too long to be a password is refused too. A password checked and found
 * right whose hash the hasher's parameters have since outgrown is hashed again.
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
     * @param  ConnectionInterface  $database  The transaction a change runs in.
     * @param  Hasher  $hasher  Laravel's hasher.
     * @param  SettingsReader  $settings  The least lengths.
     * @param  SecondFactorStates  $secondFactors  Whether the person has a second factor.
     */
    public function __construct(
        private ConnectionInterface $database,
        private Hasher $hasher,
        private SettingsReader $settings,
        private SecondFactorStates $secondFactors,
    ) {}

    /**
     * Whether a password is the person's.
     *
     * @param  ?Person  $person  The person the address named; null when it named nobody.
     * @param  string  $password  The password typed.
     * @return bool False for nobody, a person with no password, or a wrong one, each after the same work.
     */
    public function matches(?Person $person, #[\SensitiveParameter] string $password): bool
    {
        $stored = $person === null ? null : Password::query()->where('person_id', $person->id)->first();
        $right = $this->hasher->check($password, $stored->hash ?? self::STAND_IN_HASH);
        if (! $right || $stored === null) {
            return false;
        }
        if ($this->hasher->needsRehash($stored->hash)) {
            $this->set($person, $password);
        }

        return true;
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
     * What is wrong with a password the person chose; null when nothing is.
     *
     * @param  Person  $person  The person.
     * @param  string  $password  The password chosen.
     * @return ?string The reason, for the person.
     */
    public function refusalOf(Person $person, #[\SensitiveParameter] string $password): ?string
    {
        $least = $this->leastLength($person);
        $length = mb_strlen($password);
        if ($length < $least) {
            return "A password has at least {$least} characters. Any characters will do: a few words make a good one.";
        }
        if ($length > self::GREATEST_LENGTH) {
            return 'A password has at most '.self::GREATEST_LENGTH.' characters.';
        }

        return null;
    }

    /**
     * The least length of the person's password.
     *
     * @param  Person  $person  The person.
     */
    public function leastLength(Person $person): int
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
    public function suggestedLength(Person $person): ?int
    {
        return $this->leastLength($person) < self::SUGGESTED_LENGTH ? self::SUGGESTED_LENGTH : null;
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

        return $this->database->transaction(static function () use ($person, $hash): Password {
            $stored = Password::query()->where('person_id', $person->id)->lockForUpdate()->first() ?? new Password(['person_id' => $person->id]);
            $stored->hash = $hash;
            $stored->save();

            return $stored;
        });
    }
}
