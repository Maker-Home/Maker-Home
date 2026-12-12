<?php

declare(strict_types=1);

namespace Tests\Feature\Samples;

use App\Contracts\Memberships\MembershipStatuses;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\EnvironmentName;
use App\Enums\Memberships\MembershipStatus;
use App\Enums\People\ContactPointType;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Services\Agreements\AgreementSignatures;
use App\Services\Permissions\RoleGrantReader;
use App\Services\Permissions\RoleGrantService;
use App\Services\SignInPages\Passwords;
use App\Services\SignInPages\SignInAccounts;
use App\Services\SignInPages\SignInFlows;
use App\Support\Permissions\StartingRoles;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\SignInPages\SampleAdmin;
use Database\Fixtures\Samples\SampleAgreements;
use Database\Fixtures\Samples\SamplePerson;
use Database\Fixtures\Samples\SampleRoster;
use Database\Fixtures\Samples\SampleSize;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\FrontendSignIn\FrontendSignInTestCase;
use Tests\Support\Database\ClassDatabaseOfItsOwn;

/**
 * The sample people who are said to sign in, after a load of the samples, through the operation a
 * first-party frontend signs a password in with (docs/design.md OPS-37): each of them signs in with the
 * password the load's output names, which the rule for a member's password takes, and a wrong one is
 * refused; a person an earlier load gave the sample admin's short password is given theirs by the next load,
 * once. The second sample sign-in, who signs in as `membership`, is there, an adult member in good standing
 * who signed the agreement, holding the Membership role with no limit and no end and no other role; the
 * load's output names them, and a second load adds nothing. On a developer's machine they sign in with no
 * second factor asked and the role's powers live: they reach what the role gives, are refused what it does
 * not, and hold the permissions any holder of the role holds, from which the admin's menu is drawn. Loading
 * the samples says that the development frontend's key passes on sign-ins (docs/design.md API-14, API-17).
 */
final class SamplePeopleSignInTest extends FrontendSignInTestCase
{
    use ClassDatabaseOfItsOwn;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        [$exit, $output] = $this->runCommand('mh:db:load-samples');
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('sign in with the password '.SamplePerson::SIGN_IN_PASSWORD.'.', $output);
        $this->assertStringContainsString('signs in with '.SampleAdmin::MEMBERSHIP_ADDRESS.', or as '.SampleAdmin::MEMBERSHIP_SHORT_NAME.' on a developer\'s machine, with the password '.SampleAdmin::MEMBERSHIP_PASSWORD.'.', $output);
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

    public function test_after_a_load_the_second_sample_sign_in_is_a_member_in_good_standing_holding_the_membership_role_alone(): void
    {
        $person = $this->app->make(SignInAccounts::class)->byAddress(SampleAdmin::MEMBERSHIP_ADDRESS);
        $this->assertNotNull($person);
        $this->assertSame(SampleAdmin::MEMBERSHIP_NAME, $person->display_name);

        $held = $this->app->make(RoleGrantService::class)->listGrantedRoles($person);
        $this->assertCount(1, $held, 'One role and no other.');
        $this->assertSame(StartingRoles::keyOf(StartingRoles::MEMBERSHIP), $held[0]->role->starting_key);
        $this->assertNull($held[0]->grant->ends_at);
        $this->assertNull($held[0]->grant->limit_type);
        $this->assertSame(MembershipStatus::Good, $this->app->make(MembershipStatuses::class)->getStatusNow($person)->status);
        $placeAgreement = $this->app->make(SampleAgreements::class)->liabilityWaiver();
        $this->assertTrue($this->app->make(AgreementSignatures::class)->isCurrent($person, $placeAgreement, new \DateTimeImmutable));
        $this->assertNotNull($person->date_of_birth);
        $this->assertGreaterThanOrEqual(18, (new \DateTimeImmutable($person->date_of_birth))->diff(new \DateTimeImmutable)->y);

        [$exit, $output] = $this->runCommand('mh:db:load-samples');
        $this->assertSame(0, $exit, $output);
        $this->assertStringContainsString('Sample people: 0 made', $output, 'A later load adds nothing.');
        $this->assertCount(1, $this->app->make(RoleGrantService::class)->listGrantedRoles($person));
    }

    public function test_on_a_developers_machine_they_sign_in_with_live_powers_and_reach_what_the_role_gives_and_nothing_else(): void
    {
        $this->inEnvironment(EnvironmentName::Local);

        $response = $this->signIn(SampleAdmin::MEMBERSHIP_SHORT_NAME, SampleAdmin::MEMBERSHIP_PASSWORD);

        $response->assertStatus(200)->assertJsonPath('state', 'signedIn');
        $headers = $this->tokenFor($this->handleOf($response));
        $this->callOperation('GET', '/api/v1/people', headers: $headers)->assertStatus(200);
        $this->callOperation('GET', '/api/v1/roles', headers: $headers)->assertStatus(403);
        $current = $this->callOperation('GET', '/api/v1/tokens/current', headers: $headers)->assertStatus(200)
            ->assertJsonPath('rolePowersLive', true)
            ->assertJsonPath('factors.1.factor', 'developmentSignIn');
        $role = $this->app->make(RoleGrantReader::class)->inUse()->where('starting_key', StartingRoles::keyOf(StartingRoles::MEMBERSHIP))->sole();
        $this->assertInstanceOf(Role::class, $role);
        $given = array_map(static fn (Permission $permission): string => $permission->value, $this->app->make(RoleGrantReader::class)->listGrantedPermissions($role));
        $status = array_map(static fn (Permission $permission): string => $permission->value, array_filter(Permission::cases(), static fn (Permission $permission): bool => $permission->grantedInGoodStanding()));
        $expected = array_values(array_unique([...$given, ...$status]));
        $held = $current->json('grantedPermissions');
        sort($expected);
        sort($held);
        $this->assertSame($expected, $held, 'The permissions any holder of the role in good standing holds, and no other.');
    }

    public function test_loading_the_samples_says_the_development_key_passes_on_sign_ins(): void
    {
        [$exit, $output] = $this->runCommand('mh:db:load-samples');

        $this->assertSame(0, $exit, $output);
        $this->assertSame(1, substr_count($output, 'The development frontend\'s key passes on sign-ins: whoever reaches this server can sign people in through the operations of a first-party frontend with it, since its text is in the repository.'));
    }

    /**
     * That a password signed its person in, or took them to the second factor their account asks: either
     * way the password was right and long enough. A sample person given a role by another test of the run
     * is asked a second factor, as the rule for a role's holder says.
     *
     * @param  TestResponse<Response>  $response  The answer of signing in.
     * @param  string  $who  Who signed in.
     */
    private function assertPasswordTaken(TestResponse $response, string $who): void
    {
        $response->assertStatus(200);
        $this->assertContains($response->json('state'), ['signedIn', 'secondFactorNeeded'], $who);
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
