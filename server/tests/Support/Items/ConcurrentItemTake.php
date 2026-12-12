<?php

declare(strict_types=1);

namespace Tests\Support\Items;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Models\People\Person;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Services\Items\Items;
use App\Services\Items\RecurringItems;
use App\Support\Items\ItemTake;
use App\Support\Refusal;
use App\Support\SettingDeclarations;
use App\Support\System\SystemSettings;
use Database\Fixtures\RecurringItemFixture;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Psr\Log\LoggerInterface;
use Tests\Support\FakeActorContext;
use Tests\Support\Payments\GivenPaymentPluginUses;
use Tests\Support\StaticSettings;

/**
 * A process of its own that takes an extra item at the same moment as others, as two people pressing
 * at once do, for the tests of things sent together: several run together against the run's database,
 * each booting the application afresh and reading the test's own plugin folders, so their takes truly
 * meet. Started as `php -r` with the run's environment; once booted it says `ready` on a line of its own
 * and waits at the gate, a session lock the test holds, then takes the item for its holder and prints
 * `taken`, or the refusal's code. An exception is left to end the process with its message, which the test
 * reads as a failure.
 */
final class ConcurrentItemTake
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $holderId  The public id of the person who takes it, who pays for themselves.
     * @param  string  $termId  The public id of the term.
     * @param  string  $currency  The organization's currency, as the test sets it.
     * @param  string  $folders  The test's own plugin folders.
     * @param  string  $gate  The session lock to wait at.
     */
    public static function command(string $holderId, string $termId, string $currency, string $folders, string $gate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.implode(', ', array_map(static fn (string $value): string => var_export($value, true), [$holderId, $termId, $currency, $folders, $gate])).');';
    }

    /**
     * Boot the application, wait at the gate and take the item.
     *
     * @param  string  $holderId  The person's public id.
     * @param  string  $termId  The term's public id.
     * @param  string  $currency  The organization's currency.
     * @param  string  $folders  The test's own plugin folders.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or an id names nothing.
     */
    public static function run(string $holderId, string $termId, string $currency, string $folders, string $gate): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        $settings = [];
        foreach ($app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $settings[$name] = $declaration->default;
        }
        $settings[SystemSettings::ORGANIZATION_CURRENCY] = $currency;
        $app->instance(SettingsReader::class, $given = new StaticSettings($settings));
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
        $app->instance(PluginFolders::class, new PluginFolders([$folders, dirname(__DIR__).'/Integrations/Plugins'], $app->make(LoggerInterface::class)));
        GivenPaymentPluginUses::giveEveryPluginInUse($given, $app->make(PluginRegistry::class));
        $holder = (new Person)->newQuery()->where('public_id', $holderId)->first() ?? throw new \RuntimeException('No such person.');
        $term = $app->make(Items::class)->findTerm($termId)[0] ?? throw new \RuntimeException('No such term.');
        $holdings = $app->make(RecurringItems::class);
        $shown = RecurringItemFixture::shown($holdings, $holder, $term);
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
        $result = $holdings->take(new ItemTake($holder, $term, $holder, $shown));
        fwrite(STDOUT, $result instanceof Refusal ? $result->code->value : 'taken');
    }
}
