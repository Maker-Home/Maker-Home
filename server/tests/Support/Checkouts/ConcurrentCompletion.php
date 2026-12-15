<?php

declare(strict_types=1);

namespace Tests\Support\Checkouts;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\People\PersonRepository;
use App\Contracts\SettingsReader;
use App\Enums\Purchases\PurchaseType;
use App\Services\Checkouts\Checkouts;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Support\Checkouts\CheckoutView;
use App\Support\Payments\PaymentsQueue;
use App\Support\Purchases\PurchaseTypes;
use App\Support\SettingDeclarations;
use App\Support\System\SystemSettings;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Psr\Log\LoggerInterface;
use Tests\Support\FakeActorContext;
use Tests\Support\Purchases\TestPurchaseType;
use Tests\Support\StaticSettings;

/**
 * A process of its own that completes a checkout at the same moment as others, as a payer's second press
 * does, for the tests of presses sent together (docs/design.md PAY-2, API-4): several run together
 * against the run's database, each booting the application afresh, so their completions truly meet.
 * Started as `php -r` with the run's environment; it reads the test's plugin folders and the settings'
 * defaults with the test's currency, orders on the test's queue, and, for a purchase, places it as the test's purchase type. Once booted it says `ready`
 * on a line of its own and waits at the gate, a session lock the test holds, then completes, and prints
 * the checkout's state as completing answers it, or the refusal's code.
 */
final class ConcurrentCompletion
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $checkoutId  The checkout's public id.
     * @param  array<string, mixed>  $entry  What the payer's entry gave.
     * @param  string  $folders  The test's plugin folder.
     * @param  string  $queue  The test's queue of calls to a payment company.
     * @param  string  $currency  The organization's currency the test charges in.
     * @param  string  $gate  The session lock to wait at.
     */
    public static function command(string $checkoutId, array $entry, string $folders, string $queue, string $currency, string $gate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.implode(', ', array_map(static fn (string $value): string => var_export($value, true), [$checkoutId, json_encode($entry, JSON_THROW_ON_ERROR), $folders, $queue, $currency, $gate])).');';
    }

    /**
     * Boot the application, wait at the gate and complete.
     *
     * @param  string  $checkoutId  The checkout's public id.
     * @param  string  $entry  What the payer's entry gave, as JSON.
     * @param  string  $folders  The test's plugin folder.
     * @param  string  $queue  The test's queue of calls to a payment company.
     * @param  string  $currency  The organization's currency the test charges in.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or the checkout is not there.
     */
    public static function run(string $checkoutId, string $entry, string $folders, string $queue, string $currency, string $gate): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
        $settings = [];
        foreach ($app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $settings[$name] = $declaration->default;
        }
        $settings[SystemSettings::ORGANIZATION_CURRENCY] = $currency;
        $app->instance(SettingsReader::class, new StaticSettings($settings));
        $app->instance(PluginFolders::class, new PluginFolders([$folders, base_path('tests/Support/Integrations/Plugins')], $app->make(LoggerInterface::class)));
        $app->forgetInstance(PluginRegistry::class);
        $app->instance(PaymentsQueue::class, new PaymentsQueue($queue));
        $types = new PurchaseTypes;
        $types->add(PurchaseType::SessionRegistration, static fn (): TestPurchaseType => new TestPurchaseType($app->make(PersonRepository::class), $app->make(NamedLock::class)));
        $app->instance(PurchaseTypes::class, $types);
        $checkouts = $app->make(Checkouts::class);
        $checkout = $checkouts->find($checkoutId) ?? throw new \RuntimeException('No such checkout.');
        $given = json_decode($entry, true, 512, JSON_THROW_ON_ERROR);
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
        $result = $checkouts->complete($checkout, is_array($given) ? $given : []);
        fwrite(STDOUT, $result instanceof CheckoutView ? $result->state->value : $result->code->value);
    }
}
