<?php

declare(strict_types=1);

namespace Tests\Support\Billing;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\People\Person;
use App\Services\Billing\EndedTermVoids;
use App\Services\Ledger\Ledger;
use App\Support\Ledger\NewPayment;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use App\Support\SettingDeclarations;
use App\Support\System\SystemSettings;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * A process of its own that does one piece of work on an ended term at the same moment as another, for the
 * test of a payment and the job that voids ended terms sent together (docs/design.md PAY-29, R645): it boots
 * the application afresh against the run's database at the test's moment, says `ready` on a line of its
 * own, waits at the gate, a session lock the test holds, then works and prints its answer on one line.
 *
 * The work, each with what it is given and what it prints:
 * - `voidEnded` (nothing): runs the job's work once, as the hourly job does, and prints how many lines it voided.
 * - `pay` (invoice, amount): records a payment of the invoice's line through a plugin, and prints `paid`
 *   or the refusal's code.
 */
final class ConcurrentEndedTermVoid
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $work  One of the pieces of work above.
     * @param  list<string>  $values  What it is given, in the order above.
     * @param  string  $currency  The organization's currency, as the test sets it.
     * @param  string  $moment  The test's moment, ISO 8601.
     * @param  string  $gate  The session lock to wait at.
     */
    public static function command(string $work, array $values, string $currency, string $moment, string $gate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.implode(', ', array_map(static fn (string|array $value): string => var_export($value, true), [$work, $values, $currency, $moment, $gate])).');';
    }

    /**
     * Boot the application, wait at the gate and work.
     *
     * @param  string  $work  One of the pieces of work above.
     * @param  list<string>  $values  What it is given.
     * @param  string  $currency  The organization's currency.
     * @param  string  $moment  The test's moment.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or a record named is not there.
     * @throws \LogicException When the work is not one of those above.
     */
    public static function run(string $work, array $values, string $currency, string $moment, string $gate): void
    {
        /** @var Application $app */
        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->make(ConsoleKernel::class)->bootstrap();
        Carbon::setTestNow($moment);
        CarbonImmutable::setTestNow($moment);
        $settings = [];
        foreach ($app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $settings[$name] = $declaration->default;
        }
        $settings[SystemSettings::ORGANIZATION_CURRENCY] = $currency;
        $app->instance(SettingsReader::class, new StaticSettings($settings));
        $act = match ($work) {
            'voidEnded' => self::voiding($app),
            'pay' => self::paying($app, $values[0], (int) $values[1], $currency),
            default => throw new \LogicException("No such work: {$work}."),
        };
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->acquireForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseForSession($gate);
        fwrite(STDOUT, $act());
    }

    /**
     * Run the job's work once.
     *
     * @param  Application  $app  The application.
     * @return \Closure(): string The work, answering what it prints.
     */
    private static function voiding(Application $app): \Closure
    {
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::job('scheduledJob:voidEndedTerms')));
        $voids = $app->make(EndedTermVoids::class);

        return static fn (): string => (string) $voids->voidDue();
    }

    /**
     * Record a payment of an invoice's line.
     *
     * @param  Application  $app  The application.
     * @param  string  $invoiceId  The invoice's public id.
     * @param  int  $amount  What is paid, in minor units.
     * @param  string  $currency  Its currency.
     * @return \Closure(): string The work, answering what it prints.
     *
     * @throws \RuntimeException When the invoice or its payer is not there.
     */
    private static function paying(Application $app, string $invoiceId, int $amount, string $currency): \Closure
    {
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::job('queuedJob:payments')));
        $invoice = (new Invoice)->newQuery()->where('public_id', $invoiceId)->first() ?? throw new \RuntimeException('No such invoice.');
        $payer = (new Person)->newQuery()->whereKey($invoice->payer_person_id)->first() ?? throw new \RuntimeException('No such payer.');
        $lines = array_values((new InvoiceLine)->newQuery()->where('invoice_id', $invoice->id)->orderBy('id')->get()->all());
        $ledger = $app->make(Ledger::class);

        return static function () use ($ledger, $payer, $lines, $amount, $currency): string {
            $paid = $ledger->recordPayment(new NewPayment($payer, new Money($amount, $currency), LedgerPaymentMethod::Plugin, 'charge.race-'.bin2hex(random_bytes(6)), CarbonImmutable::now()->format('Y-m-d'), $lines, pluginId: 'race-'.bin2hex(random_bytes(4))));

            return $paid instanceof Refusal ? $paid->code->value : 'paid';
        };
    }
}
