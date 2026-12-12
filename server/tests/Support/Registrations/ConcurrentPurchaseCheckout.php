<?php

declare(strict_types=1);

namespace Tests\Support\Registrations;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Enums\Payments\PaymentPluginUse;
use App\Models\Purchases\Purchase;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Services\Purchases\PurchaseCheckouts;
use App\Services\Purchases\Purchases;
use App\Support\Checkouts\StartedCheckout;
use App\Support\Memberships\Money;
use App\Support\SettingDeclarations;
use App\Support\System\SystemSettings;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Foundation\Application;
use Psr\Log\LoggerInterface;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * A process of its own in which a checkout of a purchase is begun at the same moment as something else,
 * for the tests of things sent together. Started as `php -r` with the run's environment; once booted it
 * says `ready` on a line of its own and waits at the gate, a session lock the test holds, then begins the
 * checkout for the total it is given, in a transaction of its own that a refusal rolls back whole, as the
 * operation's does, and prints `begun`, or the refusal's code. An exception is left to end the process with
 * its message, which the test reads as a failure.
 */
final class ConcurrentPurchaseCheckout
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $purchaseId  The public id of the purchase.
     * @param  string  $pluginId  The payment plugin's id.
     * @param  int  $shown  The total the caller was shown, in minor units of the currency.
     * @param  string  $currency  The organization's currency, as the test sets it.
     * @param  string  $folders  The test's own plugin folder, which holds the test's payment plugin.
     * @param  string  $gate  The session lock to wait at.
     */
    public static function command(string $purchaseId, string $pluginId, int $shown, string $currency, string $folders, string $gate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.implode(', ', array_map(static fn (string $value): string => var_export($value, true), [$purchaseId, $pluginId, (string) $shown, $currency, $folders, $gate])).');';
    }

    /**
     * Boot the application, wait at the gate and begin the checkout.
     *
     * @param  string  $purchaseId  The purchase's public id.
     * @param  string  $pluginId  The payment plugin's id.
     * @param  string  $shown  The total shown, in minor units.
     * @param  string  $currency  The organization's currency.
     * @param  string  $folders  The test's own plugin folder.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or an id names nothing.
     */
    public static function run(string $purchaseId, string $pluginId, string $shown, string $currency, string $folders, string $gate): void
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
        $purchase = (new Purchase)->newQuery()->where('public_id', $purchaseId)->first() ?? throw new \RuntimeException('No such purchase.');
        $plugin = $app->make(PluginRegistry::class)->find($pluginId) ?? throw new \RuntimeException('No such plugin.');
        $attempt = $app->make(Purchases::class)->attemptOf($purchase, '192.0.2.20', false);
        $checkouts = $app->make(PurchaseCheckouts::class);
        $database = $app->make(ConnectionInterface::class);
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
        $database->beginTransaction();
        $result = $checkouts->begin($purchase, $plugin, PaymentPluginUse::SinglePayments, false, null, null, null, $attempt, null, null, new Money((int) $shown, $currency));
        if ($result instanceof StartedCheckout) {
            $database->commit();
            fwrite(STDOUT, 'begun');

            return;
        }
        $database->rollBack();
        fwrite(STDOUT, $result->code->value);
    }
}
