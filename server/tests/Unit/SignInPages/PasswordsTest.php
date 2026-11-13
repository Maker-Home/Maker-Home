<?php

declare(strict_types=1);

namespace Tests\Unit\SignInPages;

use App\Contracts\People\SecondFactorStates;
use App\Contracts\SettingsReader;
use App\Models\People\Person;
use App\Services\SignInPages\Passwords;
use App\Support\SignInPages\PasswordCost;
use App\Support\SignInPages\SignInPagesSettings;
use Illuminate\Contracts\Hashing\Hasher;
use Illuminate\Hashing\Argon2IdHasher;
use Tests\Support\SignInPages\ChosenSecondFactors;
use Tests\Support\SignInPages\CountingHasher;
use Tests\Support\StaticSettings;
use Tests\TestCase;

/**
 * What a password must be, and the work of checking one (docs/design.md SEC-16, SEC-20, R28): a least
 * length, a setting, shorter beside a second factor, and no rule about kinds of character; and a check
 * for nobody is made against a stand-in hash of the hasher's own method and parameters, so it takes the
 * same work and says no.
 */
final class PasswordsTest extends TestCase
{
    public function test_a_password_has_a_least_length_shorter_beside_a_second_factor_and_no_rule_about_characters(): void
    {
        $secondFactors = new ChosenSecondFactors;
        $this->app->instance(SecondFactorStates::class, $secondFactors);
        $this->app->instance(SettingsReader::class, new StaticSettings([SignInPagesSettings::PASSWORD_LEAST_LENGTH => 15, SignInPagesSettings::PASSWORD_LEAST_LENGTH_WITH_SECOND_FACTOR => 8]));
        $passwords = $this->app->make(Passwords::class);
        $alone = new Person;
        $alone->id = 1;
        $withFactor = new Person;
        $withFactor->id = 2;
        $secondFactors->give($withFactor);

        $this->assertNotNull($passwords->refusalOf($alone, str_repeat('a', 14)));
        $this->assertNull($passwords->refusalOf($alone, str_repeat('a', 15)), 'Any characters will do.');
        $this->assertNull($passwords->refusalOf($withFactor, 'eight ch'));
        $this->assertNotNull($passwords->refusalOf($withFactor, 'seven c'));
        $this->assertNull($passwords->suggestedLength($alone), 'A least length that already asks as much is not topped by a suggestion.');
        $this->assertSame(15, $passwords->suggestedLength($withFactor));
        $this->assertNotNull($passwords->refusalOf($alone, str_repeat('b', Passwords::GREATEST_LENGTH + 1)));
    }

    public function test_a_check_for_nobody_is_made_once_against_a_hash_of_the_full_cost_and_says_no(): void
    {
        $real = $this->app->make('hash')->driver();
        $hasher = new CountingHasher($real);
        $this->app->instance(Hasher::class, $hasher);
        $passwords = $this->app->make(Passwords::class);
        $standIn = (new \ReflectionClassConstant(Passwords::class, 'STAND_IN_HASH'))->getValue();
        $this->assertIsString($standIn);

        $this->assertFalse($passwords->matches(null, 'any password at all'));
        $this->assertSame(1, $hasher->checks);
        // The stand-in is held to the full cost, which a test run does not hash at (config/hashing.php).
        $full = new Argon2IdHasher([...PasswordCost::FULL, 'verify' => true]);
        $this->assertFalse($full->needsRehash($standIn), 'The stand-in is made with the method and the full cost.');
        $this->assertSame($full->info($full->make('x'))['options'], $full->info($standIn)['options']);
    }
}
