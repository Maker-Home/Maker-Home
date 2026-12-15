<?php

declare(strict_types=1);

namespace Tests\Feature\SignInPages;

use App\Enums\EnvironmentName;
use App\Http\Controllers\SignIn\SignInPage;
use App\Models\People\Person;
use App\Services\SignInPages\PasswordChecks;
use App\Support\Database\RuntimeEnvironment;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\SignInPages\SampleAdmins;

/**
 * The short sign-in of a developer's machine (docs/design.md OPS-37), for each sample admin: where the
 * environment is named as a developer's machine, the password form takes `admin` and `membership` for
 * their sample addresses, its field lets the browser send them, and the page says so in a line each. In a
 * test run as it normally is and in production the page and the field are as for anybody, and each short
 * name is an address nobody has, with the sample admins on file all the same.
 */
final class SampleAdminSignInTest extends SignInPagesTestCase
{
    use SampleAdmins;

    /** The lines the page shows where the short sign-in is offered, one for each sample admin. */
    private const array LINES = [
        'On this development machine you can sign in as admin with the password admin.',
        'On this development machine you can sign in as membership with the password membership.',
    ];

    /** The address field as it is for anybody. */
    private const string EMAIL_FIELD = '<input id="password-address" name="address" type="email" autocomplete="username webauthn" required value="">';

    #[DataProvider('sampleAdmins')]
    public function test_on_a_developers_machine_the_short_name_with_its_password_signs_the_sample_admin_in(string $address, string $shortName, string $password, string $roleOperation): void
    {
        $admin = $this->sampleAdminAt($address);
        $this->inEnvironment(EnvironmentName::Local);
        $before = count($this->openSessionsOf($admin));

        $page = $this->browse('GET', '/signIn');
        $signedIn = $this->signInWithPassword($shortName, $password);

        $page->assertStatus(200)->assertSeeInOrder(self::LINES);
        $page->assertSee('<input id="password-address" name="address" type="text" autocomplete="username webauthn" required value="">', false);
        $this->assertNotSame('/signIn', $this->pathOf($signedIn), 'The browser is signed in, not sent back to the form.');
        $sessions = $this->openSessionsOf($admin);
        $this->assertCount($before + 1, $sessions);
        $this->assertNotNull($sessions[count($sessions) - 1]->password_proven_at);
    }

    #[DataProvider('sampleAdmins')]
    public function test_on_a_developers_machine_a_wrong_password_for_the_short_name_is_the_ordinary_refusal(string $address, string $shortName, string $password, string $roleOperation): void
    {
        $admin = $this->sampleAdminAt($address);
        $this->inEnvironment(EnvironmentName::Local);

        $this->assertOrdinaryRefusal($admin, $shortName, 'not the password of anybody');
    }

    #[DataProvider('sampleAdmins')]
    public function test_in_a_test_run_the_short_name_is_an_address_nobody_has_and_the_page_is_as_for_anybody(string $address, string $shortName, string $password, string $roleOperation): void
    {
        $admin = $this->sampleAdminAt($address);

        $this->assertPageAsForAnybody();
        $this->assertOrdinaryRefusal($admin, $shortName, $password);
    }

    #[DataProvider('sampleAdmins')]
    public function test_in_production_the_short_name_is_an_address_nobody_has_and_the_page_is_as_for_anybody(string $address, string $shortName, string $password, string $roleOperation): void
    {
        $admin = $this->sampleAdminAt($address);
        $this->inEnvironment(EnvironmentName::Production);

        $this->assertPageAsForAnybody();
        $this->assertOrdinaryRefusal($admin, $shortName, $password);
    }

    #[DataProvider('sampleAdmins')]
    public function test_anywhere_but_a_developers_machine_the_sample_password_is_too_short_to_sign_in_even_at_the_full_address(string $address, string $shortName, string $password, string $roleOperation): void
    {
        $admin = $this->sampleAdminAt($address);
        foreach ([EnvironmentName::Production, null] as $name) {
            if ($name !== null) {
                $this->inEnvironment($name);
            }
            $this->cookie = null;
            $before = count($this->openSessionsOf($admin));

            $refused = $this->signInWithPassword($address, $password);

            $this->assertSame('/signIn', $this->pathOf($refused));
            $this->follow($refused)->assertSee(PasswordChecks::TOO_SHORT);
            $this->assertCount($before, $this->openSessionsOf($admin));
        }
    }

    /**
     * Run what follows as though in an environment.
     *
     * @param  EnvironmentName  $name  The environment.
     */
    private function inEnvironment(EnvironmentName $name): void
    {
        $this->swap(RuntimeEnvironment::class, new RuntimeEnvironment($name));
    }

    /**
     * That the sign-in page carries no line about the sample admins and the address field asks for an
     * email address.
     */
    private function assertPageAsForAnybody(): void
    {
        $this->cookie = null;
        $page = $this->browse('GET', '/signIn');

        $page->assertStatus(200)->assertDontSee('development machine')->assertDontSee(self::LINES[0])->assertDontSee(self::LINES[1]);
        $page->assertSee(self::EMAIL_FIELD, false);
    }

    /**
     * That a sign-in is sent back to the form with the ordinary answer and signs nobody in.
     *
     * @param  Person  $admin  The sample admin, who is not signed in by it.
     * @param  string  $address  The address typed.
     * @param  string  $password  The password typed.
     */
    private function assertOrdinaryRefusal(Person $admin, string $address, string $password): void
    {
        $this->cookie = null;
        $before = count($this->openSessionsOf($admin));

        $answer = $this->signInWithPassword($address, $password);

        $this->assertSame('/signIn', $this->pathOf($answer));
        $this->follow($answer)->assertStatus(200)->assertSee(SignInPage::WRONG);
        $this->assertCount($before, $this->openSessionsOf($admin), 'Nobody is signed in.');
    }
}
