<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSecurity;

use App\Contracts\PermissionAnswer;
use App\Contracts\Permissions\RolePowers;
use App\Contracts\SignIn\SignInSessions;
use App\Enums\EnvironmentName;
use App\Enums\SignInPages\PasswordCheck;
use App\Models\People\Person;
use App\Services\Permissions\PermissionFunction;
use App\Services\SecondFactor\SessionRolePowers;
use App\Services\SignIn\SignInSessionService;
use App\Services\SignInPages\Passwords;
use App\Support\Database\RuntimeEnvironment;
use App\Support\SignInPages\SampleAdmin;
use Database\Fixtures\SampleAdminFixture;

/**
 * The sample admin's own password changed through the frontend (docs/design.md OPS-37, D192, SEC-59,
 * R99): on a developer's machine the sample admin proves with the sample password, the password in use,
 * and the change goes through; anywhere else the sample password is too short to prove anything, and the
 * change is refused for want of the reauthentication. The new password itself is held to the least length either
 * way, as any person's is.
 *
 * The sample admin is one person for the whole run, so a test that changes their password sets the
 * sample password back before it ends.
 */
final class SampleAdminSecurityTest extends FrontendSecurityTestCase
{
    /** The new password the tests choose. */
    private const string NEW_PASSWORD = 'a new password of several plain words';

    public function test_on_a_developers_machine_the_sample_admin_proves_with_the_sample_password_and_changes_it(): void
    {
        $admin = $this->sampleAdmin();
        $this->inEnvironment(EnvironmentName::Local);
        $browser = $this->throughFrontend($admin, secondFactor: false);
        $path = $this->pathOf($admin, 'password');

        try {
            $reauthentication = $this->askReauthentication($browser['session'], 'changeOwnPassword', $admin);
            [$given, $handle] = $this->giveByPassword($browser['handle'], $reauthentication, SampleAdmin::PASSWORD);
            $refused = $this->callOperation('PUT', $path, ['password' => SampleAdmin::PASSWORD], $this->underHandle($browser, $handle));
            $changed = $this->callOperation('PUT', $path, ['password' => self::NEW_PASSWORD], $this->underHandle($browser, $handle));

            $this->assertTrue($given->isGiven(), 'The sample password proves on a developer\'s machine.');
            $refused->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['password']]]);
            $changed->assertStatus(204);
            $this->assertSame(PasswordCheck::Right, $this->app->make(Passwords::class)->check($admin, self::NEW_PASSWORD));
        } finally {
            $this->givePassword($admin, SampleAdmin::PASSWORD);
        }
    }

    public function test_in_production_the_sample_password_proves_nothing_and_the_change_is_refused(): void
    {
        $admin = $this->sampleAdmin();
        $this->inEnvironment(EnvironmentName::Production);
        $browser = $this->throughFrontend($admin, secondFactor: false);

        $reauthentication = $this->askReauthentication($browser['session'], 'changeOwnPassword', $admin);
        [$given, $handle] = $this->giveByPassword($browser['handle'], $reauthentication, SampleAdmin::PASSWORD);
        $refused = $this->callOperation('PUT', $this->pathOf($admin, 'password'), ['password' => self::NEW_PASSWORD], $this->underHandle($browser, $handle));

        $this->assertFalse($given->isGiven(), 'The sample password is too short to prove anything here.');
        $refused->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->assertSame(PasswordCheck::Wrong, $this->app->make(Passwords::class)->check($admin, self::NEW_PASSWORD));
    }

    /**
     * The sample admin, as the sample data makes them, with the sample password.
     */
    private function sampleAdmin(): Person
    {
        return $this->app->make(SampleAdminFixture::class)->sampleAdmin();
    }

    /**
     * Run what follows as though in an environment: the services that hold the environment, and those
     * that hold them, are made afresh, as a process started there would make them.
     *
     * @param  EnvironmentName  $name  The environment.
     */
    private function inEnvironment(EnvironmentName $name): void
    {
        $this->app->instance(RuntimeEnvironment::class, new RuntimeEnvironment($name));
        foreach ([SignInSessionService::class, SignInSessions::class, SessionRolePowers::class, RolePowers::class, PermissionFunction::class, PermissionAnswer::class] as $holds) {
            $this->app->forgetInstance($holds);
        }
    }
}
