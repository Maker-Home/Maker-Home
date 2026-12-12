<?php

declare(strict_types=1);

namespace Tests\Support\ReadIn;

use App\Contracts\ActorContext;
use App\Contracts\Capabilities\ExternalPayment;
use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Models\ReadIn\ExternalSale;
use App\Services\ReadIn\ExternalSales;
use App\Support\Memberships\Money;
use App\Support\SettingDeclarations;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * A process of its own that writes one sale a plugin reported at the same moment as another, for the tests
 * of sales written together: each boots the application afresh against the run's database, so their writes
 * truly meet. Started as `php -r` with the run's environment, it says `ready` on a line of its own and
 * waits at the gate, a session lock the test holds; then writes the sale as the reading does, and prints
 * how many sales and refunds it wrote, as `sales refunds`.
 */
final class ConcurrentExternalSale
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  int  $pluginKey  The plugin's row key.
     * @param  string  $providerReference  The company's id for the sale.
     * @param  int  $amount  What was taken, in cents of dollars.
     * @param  int  $givenBack  What was given back of it so far, in cents.
     * @param  string  $address  The customer's address; empty for none.
     * @param  int  $at  When it was taken, in seconds of the Unix epoch.
     * @param  string  $gate  The session lock to wait at.
     */
    public static function command(int $pluginKey, string $providerReference, int $amount, int $givenBack, string $address, int $at, string $gate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.implode(', ', array_map(static fn (int|string $value): string => var_export($value, true), [$pluginKey, $providerReference, $amount, $givenBack, $address, $at, $gate])).');';
    }

    /**
     * Boot the application, wait at the gate and write.
     *
     * @param  int  $pluginKey  The plugin's row key.
     * @param  string  $providerReference  The company's id for the sale.
     * @param  int  $amount  What was taken, in cents of dollars.
     * @param  int  $givenBack  What was given back of it so far, in cents.
     * @param  string  $address  The customer's address; empty for none.
     * @param  int  $at  When it was taken, in seconds of the Unix epoch.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute.
     */
    public static function run(int $pluginKey, string $providerReference, int $amount, int $givenBack, string $address, int $at, string $gate): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::job('queuedJob:readIn.readExternalSales')));
        $settings = [];
        foreach ($app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $settings[$name] = $declaration->default;
        }
        $app->instance(SettingsReader::class, new StaticSettings($settings));
        $sales = $app->make(ExternalSales::class);
        $payment = new ExternalPayment(
            $providerReference,
            null,
            new Money($amount, 'USD'),
            null,
            (new \DateTimeImmutable)->setTimestamp($at),
            payerAddress: $address === '' ? null : $address,
            givenBack: $givenBack === 0 ? null : new Money($givenBack, 'USD'),
        );

        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
        $written = $sales->record($pluginKey, $payment);
        $sold = count(array_filter($written, static fn (object $row): bool => $row instanceof ExternalSale));
        fwrite(STDOUT, $sold.' '.(count($written) - $sold));
    }
}
