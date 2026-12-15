<?php

declare(strict_types=1);

namespace Tests\Support\Challenges;

use App\Contracts\ActorContext;
use App\Contracts\Capabilities\ChallengeInterface;
use App\Contracts\Payments\CheckoutGuard;
use App\Enums\Integrations\ChallengeForm;
use App\Enums\Integrations\PluginState;
use App\Http\Resources\Challenges\Challenge;
use App\Services\Challenges\Challenges;
use App\Services\CheckoutGuard\CheckoutChallenges;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Services\SignInPages\SignInChallenges;
use App\Services\SignInPages\SignInPageChallenges;
use App\Support\Challenges\SentChallengeAnswer;
use App\Support\Integrations\InstalledPlugin;
use Illuminate\Support\Facades\DB;
use Psr\Log\NullLogger;
use Tests\Support\CheckoutGuard\TestChallengePlugin;
use Tests\Support\FakeActorContext;

/**
 * A challenge plugin of the test's own, installed in a folder of its own and turned on as an admin would,
 * the only one in use, so every public sign-in step and checkout asks it of a caller who is nobody
 * (docs/design.md SEC-15). Its answers pass by {@see TestChallengePlugin}'s rule, for the type of form
 * they were issued for alone.
 */
trait ChallengeOn
{
    /**
     * Install the test's challenge plugin and turn it on.
     */
    protected function turnChallengeOn(): InstalledPlugin
    {
        TestChallengePlugin::$refusing = false;
        TestChallengePlugin::$lastAddress = null;
        $root = sys_get_temp_dir().'/challengeOn-'.bin2hex(random_bytes(8));
        $name = 'Challenge'.bin2hex(random_bytes(6));
        mkdir($root.'/'.$name, 0o700, true);
        file_put_contents($root.'/'.$name.'/manifest.json', json_encode([
            'name' => $name,
            'version' => '1.0.0',
            'description' => 'A challenge for the tests.',
            'capability' => 'challengeInterface',
            'contractVersion' => ChallengeInterface::VERSION,
            'class' => TestChallengePlugin::class,
            'abilities' => [],
            'settings' => [],
            'leastAuthority' => 'Nothing outside this process.',
            'services' => [],
            'listensTo' => [],
            'local' => true,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $this->swap(PluginFolders::class, new PluginFolders([$root], new NullLogger));
        foreach ([PluginRegistry::class, Challenges::class, CheckoutChallenges::class, CheckoutGuard::class, SignInChallenges::class, SignInPageChallenges::class] as $holdsRegistry) {
            $this->app->forgetInstance($holdsRegistry);
        }
        $found = null;
        foreach ($this->app->make(PluginRegistry::class)->installed() as $plugin) {
            if ($plugin->name() === $name) {
                $found = $plugin;
            }
        }
        $this->assertInstanceOf(InstalledPlugin::class, $found);
        $administration = $this->app->make(PluginAdministration::class);
        $inUse = $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), static fn (): mixed => DB::transaction(static fn (): mixed => $administration->changeState($found, PluginState::InUse)));
        $this->assertInstanceOf(InstalledPlugin::class, $inUse);

        return $inUse;
    }

    /**
     * A passing answer to a fresh challenge of the test's plugin, for a type of form.
     *
     * @param  ChallengeForm  $form  The type of form it is issued for.
     */
    protected function passingChallengeAnswer(ChallengeForm $form = ChallengeForm::SignIn): string
    {
        $challenge = $this->app->make(Challenges::class)->issue($form, '192.0.2.1');
        $this->assertInstanceOf(Challenge::class, $challenge);
        $read = SentChallengeAnswer::read($challenge->challengeId.'.x');
        $this->assertNotNull($read);

        return $challenge->challengeId.'.'.TestChallengePlugin::passingResponse($read->challengeId);
    }
}
