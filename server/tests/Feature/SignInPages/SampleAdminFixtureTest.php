<?php

declare(strict_types=1);

namespace Tests\Feature\SignInPages;

use App\Contracts\People\SignInAddressRepository;
use App\Enums\EnvironmentName;
use App\Enums\SignInPages\PasswordCheck;
use App\Models\People\Person;
use App\Services\Permissions\RoleGrantReader;
use App\Services\SignInPages\Passwords;
use App\Services\SignInPages\SignInAccounts;
use App\Support\Database\RuntimeEnvironment;
use App\Support\SignInPages\SampleAdmin;
use Database\Fixtures\MembershipFixture;
use Database\Fixtures\SampleAdminFixture;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The sample admin the sample data makes (docs/design.md OPS-37, D192): a person who signs in with the
 * address is made a system admin with the sample password when nobody does, the person who already
 * signs in with it is taken when somebody does, loading it again writes nothing, and production makes
 * nobody, neither the sample admin nor the second sample sign-in.
 */
final class SampleAdminFixtureTest extends SignInPagesTestCase
{
    public function test_a_new_person_is_made_a_system_admin_with_the_sample_password_when_nobody_signs_in_with_the_address(): void
    {
        $address = 'sample-admin-'.Str::lower(Str::random(10)).'@example.org';
        $this->assertFalse($this->app->make(SignInAddressRepository::class)->isSignInAddressTaken($address));

        $admin = $this->app->make(SampleAdminFixture::class)->signingInWith($address);

        $this->assertSame($admin->id, $this->app->make(SignInAccounts::class)->byAddress($address)?->id);
        $this->assertSame(SampleAdmin::NAME, $admin->display_name);
        $this->assertIsAdminWithTheSamplePassword($admin);
        $this->assertSame(0, DB::table('sign_in_links')->where('person_id', $admin->id)->count(), 'No set-up link is made or kept.');
    }

    public function test_the_person_who_already_signs_in_with_the_address_is_taken_and_a_second_load_writes_nothing(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $fixture = $this->app->make(SampleAdminFixture::class);

        $admin = $fixture->signingInWith(strtoupper($this->addressOf($person)));
        $entries = DB::table('audit_entries')->count();
        $again = $fixture->signingInWith($this->addressOf($person));

        $this->assertSame($person->id, $admin->id);
        $this->assertSame($person->id, $again->id);
        $this->assertIsAdminWithTheSamplePassword($person);
        $this->assertSame($entries, DB::table('audit_entries')->count(), 'Loading the sample admin again writes nothing.');
    }

    public function test_the_sample_admin_signs_in_with_the_sample_address(): void
    {
        $admin = $this->app->make(SampleAdminFixture::class)->sampleAdmin();

        $this->assertSame($admin->id, $this->app->make(SignInAccounts::class)->byAddress(SampleAdmin::ADDRESS)?->id);
        $this->assertIsAdminWithTheSamplePassword($admin);
    }

    public function test_production_makes_no_sample_admin(): void
    {
        $this->swap(RuntimeEnvironment::class, new RuntimeEnvironment(EnvironmentName::Production));
        $address = 'refused-admin-'.Str::lower(Str::random(10)).'@example.org';
        $people = DB::table('people')->count();

        try {
            $this->app->make(SampleAdminFixture::class)->signingInWith($address);
            $this->fail('Production made a sample admin.');
        } catch (\LogicException $refused) {
            $this->assertStringContainsString('only in development and in a test run', $refused->getMessage());
        }
        $this->assertSame($people, DB::table('people')->count());
        $this->assertNull($this->app->make(SignInAccounts::class)->byAddress($address));
    }

    public function test_production_makes_no_second_sample_sign_in(): void
    {
        $plan = $this->app->make(MembershipFixture::class)->plan();
        $this->swap(RuntimeEnvironment::class, new RuntimeEnvironment(EnvironmentName::Production));
        $people = DB::table('people')->count();

        try {
            $this->app->make(SampleAdminFixture::class)->sampleMembership($plan);
            $this->fail('Production made the second sample sign-in.');
        } catch (\LogicException $refused) {
            $this->assertStringContainsString('only in development and in a test run', $refused->getMessage());
        }
        $this->assertSame($people, DB::table('people')->count());
    }

    /**
     * That a person holds the global admin permission with no end and signs in with the sample password.
     *
     * @param  Person  $person  The person.
     */
    private function assertIsAdminWithTheSamplePassword(Person $person): void
    {
        $this->assertContains($person->id, $this->app->make(RoleGrantReader::class)->lastingSystemAdmins());
        $this->assertNotSame(PasswordCheck::Wrong, $this->app->make(Passwords::class)->check($person, SampleAdmin::PASSWORD), 'The password stored is the sample password, which only a developer\'s machine lets sign in.');
    }
}
