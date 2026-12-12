<?php

declare(strict_types=1);

namespace Tests\Support\Registrations;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Models\Checkouts\Checkout;
use App\Services\Checkouts\Checkouts;
use App\Services\Integrations\PluginFolders;
use App\Support\Refusal;
use App\Support\SettingDeclarations;
use App\Support\System\SystemSettings;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Psr\Log\LoggerInterface;
use Tests\Support\FakeActorContext;
use Tests\Support\Integrations\FakePaymentPlugin;
use Tests\Support\StaticSettings;

/**
 * A process of its own in which a checkout of a purchase is completed at the same moment as another, for
 * the tests of things sent together. Started as `php -r` with the run's environment; once booted it says
 * `ready` on a line of its own and waits at the gate, a session lock the test holds, then completes the
 * checkout as the payer's entry would and prints `ordered`, or the refusal's code. An exception is left to
 * end the process with its message, which the test reads as a failure.
 */
final class ConcurrentCheckoutCompletion
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $checkoutId  The public id of the checkout.
     * @param  string  $currency  The organization's currency, as the test sets it.
     * @param  string  $folders  The test's own plugin folder, which holds the test's payment plugin.
     * @param  string  $gate  The session lock to wait at.
     */
    public static function command(string $checkoutId, string $currency, string $folders, string $gate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.implode(', ', array_map(static fn (string $value): string => var_export($value, true), [$checkoutId, $currency, $folders, $gate])).');';
    }

    /**
     * Boot the application, wait at the gate and complete the checkout.
     *
     * @param  string  $checkoutId  The checkout's public id.
     * @param  string  $currency  The organization's currency.
     * @param  string  $folders  The test's own plugin folder.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or the id names nothing.
     */
    public static function run(string $checkoutId, string $currency, string $folders, string $gate): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        $settings = [];
        foreach ($app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $settings[$name] = $declaration->default;
        }
        $settings[SystemSettings::ORGANIZATION_CURRENCY] = $currency;
        $app->instance(SettingsReader::class, new StaticSettings($settings));
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
        $app->instance(PluginFolders::class, new PluginFolders([$folders, dirname(__DIR__).'/Integrations/Plugins'], $app->make(LoggerInterface::class)));
        $checkout = (new Checkout)->newQuery()->where('public_id', $checkoutId)->first() ?? throw new \RuntimeException('No such checkout.');
        $checkouts = $app->make(Checkouts::class);
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
        $result = $checkouts->complete($checkout, ['checkout' => FakePaymentPlugin::checkoutId($checkout->charge_reference), 'testOutcome' => 'succeeded']);
        fwrite(STDOUT, $result instanceof Refusal ? $result->code->value : 'ordered');
    }
}
