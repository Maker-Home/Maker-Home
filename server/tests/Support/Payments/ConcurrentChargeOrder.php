<?php

declare(strict_types=1);

namespace Tests\Support\Payments;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Payments\Charge;
use App\Services\Integrations\PluginFolders;
use App\Services\Ledger\LedgerReader;
use App\Services\Payments\Charger;
use App\Support\Payments\ChargeOrder;
use App\Support\Refusal;
use App\Support\SettingDeclarations;
use App\Support\System\SystemSettings;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Foundation\Application;
use Psr\Log\LoggerInterface;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * A process of its own that orders a charge of an invoice at the same moment as others, for the tests of
 * things sent together: several run together against the run's database, each booting the application
 * afresh and reading the test's own plugin folders, so their orders truly meet. Started as `php -r`
 * with the run's environment; once booted it says `ready` on a line of its own and waits at the gate, a
 * session lock the test holds, then orders in a transaction of its own and prints the charge's id, or the
 * refusal's code.
 */
final class ConcurrentChargeOrder
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $invoiceId  The invoice's public id.
     * @param  string  $currency  The organization's currency, as the test sets it.
     * @param  string  $folders  The test's own plugin folders.
     * @param  string  $gate  The session lock to wait at.
     */
    public static function command(string $invoiceId, string $currency, string $folders, string $gate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.implode(', ', array_map(static fn (string $value): string => var_export($value, true), [$invoiceId, $currency, $folders, $gate])).');';
    }

    /**
     * Boot the application, wait at the gate and order.
     *
     * @param  string  $invoiceId  The invoice's public id.
     * @param  string  $currency  The organization's currency, which the order holds the invoice's to.
     * @param  string  $folders  The test's own plugin folders.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or the invoice is not there.
     */
    public static function run(string $invoiceId, string $currency, string $folders, string $gate): void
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
        $invoice = (new Invoice)->newQuery()->where('public_id', $invoiceId)->first() ?? throw new \RuntimeException('No such invoice.');
        $ledger = $app->make(LedgerReader::class);
        $payer = $ledger->view($invoice)->payer;
        $lines = array_values(array_filter($ledger->linesOf($invoice), static fn (InvoiceLine $line): bool => $line->amount > 0));
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
        $charger = $app->make(Charger::class);
        $result = $app->make(ConnectionInterface::class)->transaction(static fn (): Charge|Refusal => $charger->chargeSavedPaymentMethod(new ChargeOrder($payer, $lines, PaymentsChargeOrigin::InvoicePayment, 'Invoice', true)));
        fwrite(STDOUT, $result instanceof Refusal ? $result->code->value : $result->public_id);
    }
}
