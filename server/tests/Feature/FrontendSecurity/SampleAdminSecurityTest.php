<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSecurity;

use App\Contracts\Authorizer;
use App\Contracts\Permissions\RolePowers;
use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\EnvironmentName;
use App\Enums\SignInPages\PasswordCheck;
use App\Services\Permissions\PermissionFunction;
use App\Services\SecondFactor\SessionRolePowers;
use App\Services\SignIn\SignInSessionService;
use App\Services\SignInPages\Passwords;
use App\Support\Database\RuntimeEnvironment;
use App\Support\SignInPages\SampleAdmin;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\SignInPages\SampleAdmins;

/**
 * The sample admins' own password changed through the frontend (docs/design.md OPS-37, SEC-59, R99): on
 * a developer's machine the sample admin proves with the sample password, the password in use, and the
 * change goes through; anywhere else a sample password proves nothing, and the change is refused for want
 * of the reauthentication, which is pinned for each sample admin. The new password itself is held to the
 * least length either way, as any person's is.
 *
 * Each sample admin is one person for the whole run, so a test that changes their password sets the
 * sample password back before it ends.
 */
final class SampleAdminSecurityTest extends FrontendSecurityTestCase
{
    use SampleAdmins;

    /** The new password the tests choose. */
    private const string NEW_PASSWORD = 'a new password of several plain words';

    public function test_on_a_developers_machine_the_sample_admin_proves_with_the_sample_password_and_changes_it(): void
    {
        $admin = $this->sampleAdminAt(SampleAdmin::ADDRESS);
        $this->inEnvironment(EnvironmentName::Local);
        $browser = $this->throughFrontend($admin, secondFactor: false);
        $path = $this->pathOf($admin, 'password');

        try {
            $reauthentication = $this->askReauthentication($browser['session'], 'changeOwnPassword', $admin);
            [$given, $handle] = $this->grantByPassword($browser['handle'], $reauthentication, SampleAdmin::PASSWORD);
            $refused = $this->callOperation('PUT', $path, ['password' => SampleAdmin::PASSWORD], $this->underHandle($browser, $handle));
            $changed = $this->callOperation('PUT', $path, ['password' => self::NEW_PASSWORD], $this->underHandle($browser, $handle));

            $this->assertTrue($given->isGranted(), 'The sample password proves on a developer\'s machine.');
            $refused->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['password']]]);
            $changed->assertStatus(204);
            $this->assertSame(PasswordCheck::Right, $this->app->make(Passwords::class)->check($admin, self::NEW_PASSWORD));
        } finally {
            $this->givePassword($admin, SampleAdmin::PASSWORD);
        }
    }

    #[DataProvider('sampleAdmins')]
    public function test_in_production_the_sample_password_proves_nothing_and_the_change_is_refused(string $address, string $shortName, string $password, string $roleOperation): void
    {
        $admin = $this->sampleAdminAt($address);
        $this->inEnvironment(EnvironmentName::Production);
        $browser = $this->throughFrontend($admin, secondFactor: false);

        $reauthentication = $this->askReauthentication($browser['session'], 'changeOwnPassword', $admin);
        [$given, $handle] = $this->grantByPassword($browser['handle'], $reauthentication, $password);
        $refused = $this->callOperation('PUT', $this->pathOf($admin, 'password'), ['password' => self::NEW_PASSWORD], $this->underHandle($browser, $handle));

        $this->assertFalse($given->isGranted(), 'The sample password is too short to prove anything here.');
        $refused->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->assertSame(PasswordCheck::Wrong, $this->app->make(Passwords::class)->check($admin, self::NEW_PASSWORD));
    }

    /**
     * Run what follows as though in an environment: the services that hold the environment, and those
     * that hold them, are made afresh, as a process started there would make them.
     *
     * @param  EnvironmentName  $name  The environment.
     */
    private function inEnvironment(EnvironmentName $name): void
    {
        $this->swap(RuntimeEnvironment::class, new RuntimeEnvironment($name));
        foreach ([SignInSessionService::class, SignInSessionRepository::class, SessionRolePowers::class, RolePowers::class, PermissionFunction::class, Authorizer::class] as $holds) {
            $this->app->forgetInstance($holds);
        }
    }
}
