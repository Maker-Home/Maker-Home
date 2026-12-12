<?php

declare(strict_types=1);

namespace Tests\Support\Billing;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\Pricing\PriceQuotes;
use App\Contracts\Recovery\RecoveryCaseRepository;
use App\Contracts\SettingsReader;
use App\Models\People\Person;
use App\Services\Billing\BillingSchedule;
use App\Services\Integrations\PluginFolders;
use App\Support\Billing\BillingRun;
use App\Support\SettingDeclarations;
use App\Support\System\SystemSettings;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Psr\Log\LoggerInterface;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;
use Tests\Support\Stubs\FakePriceQuotes;
use Tests\Support\Stubs\FakeRecoveryCaseRepository;

/**
 * One billing run of a payer's account for a day, in a process of its own, for the test that two runs at
 * once raise one invoice and order one charge: it boots the application as the worker would, waits at a
 * gate the test holds, then runs and prints the invoice's public id and the charge's, or the refusal's code.
 */
final class ConcurrentBillingRun
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $payerId  The payer's public id.
     * @param  string  $day  The day billed, `Y-m-d`.
     * @param  string  $currency  The organization's currency, as the test sets it.
     * @param  string  $folders  The test's own plugin folders.
     * @param  string  $gate  The session lock to wait at.
     */
    public static function command(string $payerId, string $day, string $currency, string $folders, string $gate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.implode(', ', array_map(static fn (string $value): string => var_export($value, true), [$payerId, $day, $currency, $folders, $gate])).');';
    }

    /**
     * Boot the application, wait at the gate and run.
     *
     * @param  string  $payerId  The payer's public id.
     * @param  string  $day  The day billed, `Y-m-d`.
     * @param  string  $currency  The organization's currency.
     * @param  string  $folders  The test's own plugin folders.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or the payer is not there.
     */
    public static function run(string $payerId, string $day, string $currency, string $folders, string $gate): void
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
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::job('queuedJob:billing')));
        $app->instance(PluginFolders::class, new PluginFolders([$folders, dirname(__DIR__).'/Integrations/Plugins'], $app->make(LoggerInterface::class)));
        $app->instance(PriceQuotes::class, new FakePriceQuotes);
        $app->instance(RecoveryCaseRepository::class, new FakeRecoveryCaseRepository);
        $payer = (new Person)->newQuery()->where('public_id', $payerId)->first() ?? throw new \RuntimeException('No such payer.');
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
        $result = $app->make(BillingSchedule::class)->run($payer, $day);
        fwrite(STDOUT, $result instanceof BillingRun ? $result->invoice->public_id.' '.($result->charge->public_id ?? '-') : $result->code->value);
    }
}
