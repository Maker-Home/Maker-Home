<?php

declare(strict_types=1);

namespace Tests\Support\LegacySubscriptions;

use App\Contracts\ActorContext;
use App\Contracts\Capabilities\SubscriptionReport;
use App\Contracts\Capabilities\SubscriptionReports;
use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Enums\Integrations\SubscriptionReportType;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use App\Support\SettingDeclarations;
use App\Support\System\SystemSettings;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Foundation\Application;
use Psr\Log\LoggerInterface;
use Tests\Support\FakeActorContext;
use Tests\Support\Integrations\FakePaymentGateway;
use Tests\Support\StaticSettings;

/**
 * A process of its own that hands the core one report of a payment received, or of its end, for a
 * subscription a payment company runs itself, as the worker of an incoming call does, at the same moment as others, for the tests
 * of reports sent together. Started as `php -r` with the run's environment, the organization's currency and
 * the test's own plugin folders; once booted it says `ready` on a line of its own and waits at the gate, a
 * session lock the test holds, then takes the report inside a transaction of its own and prints `taken`, or
 * the refusal's code.
 *
 * It is given the plugin's public id, the subscription's and the payment's ids at the company, the amount
 * in minor units, the payer's email address and the moment it was taken, as seconds, and, where it is not
 * a payment received, the report's type, which for an end leaves the payment and the amount out.
 */
final class ConcurrentSubscriptionReports
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  list<string>  $values  What it is given, in the order above.
     * @param  string  $currency  The organization's currency.
     * @param  string  $folders  The test's own plugin folders.
     * @param  string  $gate  The session lock to wait at.
     */
    public static function command(array $values, string $currency, string $folders, string $gate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.implode(', ', array_map(static fn (string|array $value): string => var_export($value, true), [$values, $currency, $folders, $gate])).');';
    }

    /**
     * Boot the application, find the plugin, wait at the gate and take the report.
     *
     * @param  list<string>  $values  What it is given.
     * @param  string  $currency  The organization's currency.
     * @param  string  $folders  The test's own plugin folders.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or the plugin is not there.
     */
    public static function run(array $values, string $currency, string $folders, string $gate): void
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
        $app->instance(PluginFolders::class, new PluginFolders([$folders, dirname(__DIR__).'/Integrations/Plugins'], $app->make(LoggerInterface::class)));
        $app->instance(FakePaymentGateway::class, new FakePaymentGateway);
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::job('queuedJob:workIncomingWebhooks')));
        [$pluginId, $subscriptionKey, $paymentReference, $amount, $email, $at] = $values;
        $type = SubscriptionReportType::from($values[6] ?? SubscriptionReportType::PaymentReceived->value);
        $plugin = $app->make(PluginRegistry::class)->find($pluginId) ?? throw new \RuntimeException('No such plugin.');
        $report = $type === SubscriptionReportType::Ended
            ? new SubscriptionReport($type, $subscriptionKey, new \DateTimeImmutable('@'.$at), providerStatus: 'subscr_cancel', payerAddress: $email)
            : new SubscriptionReport($type, $subscriptionKey, new \DateTimeImmutable('@'.$at), $paymentReference, 'Completed', new Money((int) $amount, $currency), 1, $email);
        $taker = $app->make(SubscriptionReports::class);
        $database = $app->make(ConnectionInterface::class);
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
        $result = $database->transaction(static fn (): true|Refusal => $taker->record($plugin, $report));
        fwrite(STDOUT, $result instanceof Refusal ? $result->code->value : 'taken');
    }
}
