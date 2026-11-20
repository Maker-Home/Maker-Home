<?php

declare(strict_types=1);

namespace Tests\Feature\Samples;

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\People\ContactPointType;
use App\Models\People\Person;
use App\Services\SignInPages\Passwords;
use App\Services\SignInPages\SignInFlows;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\Registrations\RegistrationSettings;
use App\Support\SignInPages\SampleAdmin;
use Database\Fixtures\Samples\SampleAgreements;
use Database\Fixtures\Samples\SamplePerson;
use Database\Fixtures\Samples\SampleRoster;
use Database\Fixtures\Samples\SampleSize;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\FrontendSignIn\FrontendSignInTestCase;

/**
 * The sample people who are said to sign in, through the operation a first-party frontend signs a password
 * in with (docs/design.md OPS-37): after a load each of them signs in with the password the load's output
 * names, which the rule for a member's password takes, and a wrong one is refused; a person an earlier
 * load gave the sample admin's short password is given theirs by the next load, once.
 */
final class SamplePeopleSignInTest extends FrontendSignInTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // The class reads its settings from its own, which name no waiver, and a load signs every registration
        // under the waiver: with none, the set's past classes are left with nobody signed up, and a later load
        // of the run, which makes only what is missing, cannot take their attendance.
        $this->settings->set(RegistrationSettings::WAIVER_AGREEMENT, $this->app->make(SampleAgreements::class)->waiver()->public_id);
        [$exit, $output] = $this->runCommand('mh:db:load-samples');
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('sign in with the password '.SamplePerson::SIGN_IN_PASSWORD.'.', $output);
    }

    public function test_each_sample_person_who_signs_in_does_so_with_the_password_named_and_a_wrong_one_is_refused(): void
    {
        // The test makes more refusals from one caller than the failure limit allows.
        $this->settings->set(RateLimitSettings::failuresPerMinute(RateLimitClass::SignIn), 1000);
        $signers = array_values(array_filter(SampleRoster::of(SampleSize::small()), static fn (SamplePerson $sample): bool => $sample->signsIn));
        $this->assertNotEmpty($signers);

        foreach ($signers as $sample) {
            $this->assertPasswordTaken($this->signIn($sample->email(), SamplePerson::SIGN_IN_PASSWORD), $sample->name());
            $this->signIn($sample->email(), 'not the password of anybody')->assertStatus(422)->assertJsonPath('error.code', 'signInRefused')->assertJsonPath('error.message', SignInFlows::WRONG);
        }
    }

    public function test_a_person_an_earlier_load_gave_the_short_password_is_given_theirs_once(): void
    {
        $sample = array_values(array_filter(SampleRoster::of(SampleSize::small()), static fn (SamplePerson $sample): bool => $sample->signsIn))[0];
        $person = $this->sample($sample);
        $passwords = $this->app->make(Passwords::class);
        DB::transaction(static fn (): mixed => $passwords->set($person, SampleAdmin::PASSWORD));
        $this->signIn($sample->email(), SampleAdmin::PASSWORD)->assertStatus(422)->assertJsonPath('error.code', 'passwordTooShort');

        [$exit, $output] = $this->runCommand('mh:db:load-samples');
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Sample people: 1 made', $output);

        $this->assertPasswordTaken($this->signIn($sample->email(), SamplePerson::SIGN_IN_PASSWORD), $sample->name());
        [$exit, $output] = $this->runCommand('mh:db:load-samples');
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Sample people: 0 made', $output, 'A later load changes nothing.');
    }

    /**
     * That a password signed its person in, or took them to the second factor their account asks: either
     * way the password was right and long enough. A sample person given a role by another test of the run
     * is asked a second factor, as the rule for a role's holder says.
     *
     * @param  TestResponse<Response>  $answer  The answer of signing in.
     * @param  string  $who  Who signed in.
     */
    private function assertPasswordTaken(TestResponse $answer, string $who): void
    {
        $answer->assertStatus(200);
        $this->assertContains($answer->json('state'), ['signedIn', 'secondFactorNeeded'], $who);
    }

    /**
     * A sample person's record, by their address.
     *
     * @param  SamplePerson  $sample  The sample person.
     */
    private function sample(SamplePerson $sample): Person
    {
        $key = DB::table('contact_points')->where('type', ContactPointType::Email->value)->where('value', $sample->email())->value('person_id');

        return (new Person)->newQuery()->whereKey((int) $key)->sole();
    }
}
