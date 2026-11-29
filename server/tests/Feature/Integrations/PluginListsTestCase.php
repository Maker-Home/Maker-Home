<?php

declare(strict_types=1);

namespace Tests\Feature\Integrations;

use App\Contracts\ActorContext;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Integrations\PluginState;
use App\Models\People\Person;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRecords;
use App\Services\Integrations\PluginRegistry;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Psr\Log\LoggerInterface;
use Tests\Feature\SignIn\SignInTestCase;
use Tests\Support\FakeActorContext;
use Tests\Support\Imports\HeldImportSource;
use Tests\Support\Imports\HeldRecords;
use Tests\Support\Integrations\PluginScript;
use Tests\Support\Integrations\TestPluginFolders;
use Tests\Support\Roles\GivesPermissions;

/**
 * The base of the tests of a place in the list of plugins and in the list of import runs: the real permission
 * function and real callers, as the sign-in tests have them, and plugin folders of each test's own, read alone,
 * with every plugin record that is on whose folder this test does not read switched off first, so a walk of the
 * list passes this test's plugins and few others. A test still never takes its plugins for the only ones.
 */
abstract class PluginListsTestCase extends SignInTestCase
{
    use GivesPermissions;

    protected TestPluginFolders $folders;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(PluginScript::class, new PluginScript);
        $this->app->instance(HeldRecords::class, new HeldRecords);
        $this->folders = new TestPluginFolders;
        $this->readFolders();
        TestPluginFolders::switchOffTheGone($this->app->make(PluginFolders::class), $this->app->make(PluginRecords::class), $this->app->make(ActorContext::class));
    }

    /**
     * A plugin of the test's own, placed and given a state as an admin gives one.
     *
     * @param  array<string, mixed>  $changes  What differs from the scripted plugin's manifest.
     * @param  PluginState  $state  Its state.
     * @param  array<string, string|int|float|bool|null>  $settings  Its settings, saved before its state.
     */
    protected function placed(array $changes = [], PluginState $state = PluginState::InUse, array $settings = []): InstalledPlugin
    {
        $name = $this->folders->place($changes);
        $this->readFolders();
        $installed = null;
        foreach ($this->app->make(PluginRegistry::class)->installed() as $plugin) {
            if ($plugin->name() === $name) {
                $installed = $plugin;
            }
        }
        $this->assertNotNull($installed, "{$name} is installed.");
        $administration = $this->app->make(PluginAdministration::class);
        $changed = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), static fn (): InstalledPlugin|Refusal => DB::transaction(static function () use ($administration, $installed, $state, $settings): InstalledPlugin|Refusal {
            $settled = $settings === [] ? $installed : $administration->changeSettings($installed, $settings);

            return $settled instanceof InstalledPlugin ? $administration->changeState($settled, $state) : $settled;
        }));
        $this->assertInstanceOf(InstalledPlugin::class, $changed);

        return $changed;
    }

    /**
     * An import source of the test's own, in use.
     */
    protected function source(): InstalledPlugin
    {
        return $this->placed([
            'capability' => 'importSourceInterface',
            'contractVersion' => '1',
            'class' => HeldImportSource::class,
            'abilities' => ['readsPeople'],
            'settings' => [],
            'leastAuthority' => null,
            'webhook' => null,
            'listensTo' => [],
        ]);
    }

    /**
     * Read the test's plugin folders again, with the registry made again, as a process starting does.
     */
    protected function readFolders(): void
    {
        $this->app->instance(PluginFolders::class, new PluginFolders([$this->folders->root], $this->app->make(LoggerInterface::class)));
        $this->app->forgetInstance(PluginRegistry::class);
    }

    /**
     * The callers a list answers, each holding exactly these permissions: a person through a role, that
     * person's personal token, and an integration key given the permissions.
     *
     * @param  list<Permission>  $permissions  What the list asks.
     * @return array<string, array<string, string>> Each caller's headers, by what it is.
     */
    protected function answeredCallers(array $permissions): array
    {
        $person = $this->holding($permissions);

        return [
            'a role that gives the permissions' => $this->signedIn($person),
            'a personal token of that person' => $this->callers->withPersonalToken($person)['headers'],
            'an integration key given the permissions' => $this->keyOf($person, $permissions),
        ];
    }

    /**
     * The callers a list refuses, with the status each is refused with.
     *
     * @param  list<Permission>  $permissions  What the list asks.
     * @return array<string, array{0: array<string, string>, 1: int}> Each caller's headers and status, by what it is.
     */
    protected function refusedCallers(array $permissions): array
    {
        $person = $this->holding($permissions);

        return [
            'no credential' => [[], 401],
            'a person without the permissions' => [$this->signedIn($this->holding([Permission::SystemRoleView])), 403],
            'a personal token whose person lacks them' => [$this->callers->withPersonalToken()['headers'], 403],
            'an integration key without them' => [$this->keyOf($person, []), 403],
            'a personal token narrowed to reading members, of a person who holds them' => [$this->callers->withPersonalToken($person, [TokenScope::MembersRead])['headers'], 403],
        ];
    }

    /**
     * The headers of a person signed in through a new client.
     *
     * @param  Person  $person  The person.
     * @return array<string, string>
     */
    protected function signedIn(Person $person): array
    {
        return $this->callers->signedIn($person)['headers'];
    }

    /**
     * A person holding a role of exactly these permissions.
     *
     * @param  list<Permission>  $permissions  What the role gives.
     */
    protected function holding(array $permissions): Person
    {
        $person = $this->people->withSignIn();
        $this->grantPermissions($person, $permissions);

        return $person;
    }

    /**
     * Every refusal for a missing permission counted so far (SEC-28).
     */
    protected function refusalsCounted(): int
    {
        return (int) DB::table('security_events')->where('type', 'permissionRefused')->sum('count');
    }

    /**
     * A key a person made, given some of their permissions.
     *
     * @param  Person  $maker  Who made it.
     * @param  list<Permission>  $permissions  What it is given.
     * @return array<string, string> The header that presents it.
     */
    private function keyOf(Person $maker, array $permissions): array
    {
        $made = $this->app->make(IntegrationKeyService::class)->make('Key '.bin2hex(random_bytes(6)), $permissions, CarbonImmutable::now()->addDays(30), null, $maker->publicId());

        return ['MH-Integration-Key' => $made->text->text()];
    }
}
