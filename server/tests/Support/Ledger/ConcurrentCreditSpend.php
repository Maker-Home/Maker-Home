<?php

declare(strict_types=1);

namespace Tests\Support\Ledger;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Models\Ledger\Invoice;
use App\Services\Ledger\Ledger;
use App\Support\Refusal;
use App\Support\SettingDeclarations;
use App\Support\System\SystemSettings;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Foundation\Application;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * A process of its own that spends a payer's credit on an invoice raised for them, as a billing run does once
 * it has raised its invoice, at the same moment as others, for the tests of things sent together: it boots
 * the application as the worker would, says `ready` on a line of its own and waits at the gate, a session
 * lock the test holds, then spends in a transaction of its own and prints how much it spent, or the refusal's
 * code. An exception is left to end the process with its message, which the test reads as a failure.
 */
final class ConcurrentCreditSpend
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $invoiceId  The public id of the invoice.
     * @param  string  $currency  The organization's currency, as the test sets it.
     * @param  string  $gate  The session lock to wait at.
     */
    public static function command(string $invoiceId, string $currency, string $gate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.implode(', ', array_map(static fn (string $value): string => var_export($value, true), [$invoiceId, $currency, $gate])).');';
    }

    /**
     * Boot the application, wait at the gate and spend.
     *
     * @param  string  $invoiceId  The invoice's public id.
     * @param  string  $currency  The organization's currency.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or the invoice is not there.
     */
    public static function run(string $invoiceId, string $currency, string $gate): void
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
        $invoice = (new Invoice)->newQuery()->where('public_id', $invoiceId)->first() ?? throw new \RuntimeException('No such invoice.');
        $ledger = $app->make(Ledger::class);
        $database = $app->make(ConnectionInterface::class);
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
        $spent = $database->transaction(static fn (): int|Refusal => $ledger->spendCredit($invoice));
        fwrite(STDOUT, $spent instanceof Refusal ? $spent->code->value : (string) $spent);
    }
}
