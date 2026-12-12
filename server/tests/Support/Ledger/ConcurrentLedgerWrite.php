<?php

declare(strict_types=1);

namespace Tests\Support\Ledger;

use App\Contracts\ActorContext;
use App\Contracts\NamedLock;
use App\Contracts\People\PersonMerger;
use App\Contracts\SettingsReader;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Models\Ledger\CreditPayout;
use App\Models\Ledger\CreditRelease;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\Payment;
use App\Models\People\Person;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Services\Ledger\PaidLineHandlers;
use App\Support\ActedBy;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\NewPayment;
use App\Support\Ledger\PricedLine;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use App\Support\SettingDeclarations;
use App\Support\System\SystemSettings;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Foundation\Application;
use Tests\Support\FakeActorContext;
use Tests\Support\StaticSettings;

/**
 * A process of its own that makes one write of the ledger at the same moment as others, for the tests of
 * writes sent together: several run together against the run's database, each booting the application
 * afresh, so their writes truly meet. Started as `php -r` with the run's environment and the
 * organization's currency the test charges in; once booted, and once it has read the records it names,
 * it says `ready` on a line of its own and waits at the gate, a session lock the test holds, then writes
 * and prints its answer on one line.
 *
 * The writes, each with what it is given and what it prints:
 * - `raise` (payer, origin key, due day): raises an invoice of one fee of 800 under the origin key, and
 *   prints the invoice's public id, or the refusal's code.
 * - `pay` (payer, invoice, reference, day, amount): records a payment through a plugin of the amount
 *   against the invoice's lines that charge, with a handler recording the lines of a membership term it
 *   pays in full, and prints `handled ` and how many it handed that handler.
 * - `confirm` (order, admin): confirms the payout order, and prints the confirmation's public id, or the
 *   refusal's code.
 * - `merge` (kept, merged): merges the second person into the first, and prints `merged`, or the
 *   refusal's code.
 * - `release` (payment, admin): releases the payment's credit awaiting a decision, and prints the
 *   release's public id, the refusal's code, or `nothing` where nothing awaited.
 */
final class ConcurrentLedgerWrite
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $write  One of the writes above.
     * @param  list<string>  $values  What it is given, in the order above.
     * @param  string  $currency  The organization's currency the test charges in.
     * @param  string  $gate  The session lock to wait at.
     */
    public static function command(string $write, array $values, string $currency, string $gate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.implode(', ', array_map(static fn (string|array $value): string => var_export($value, true), [$write, $values, $currency, $gate])).');';
    }

    /**
     * Boot the application, read what the write names, wait at the gate and write.
     *
     * @param  string  $write  One of the writes above.
     * @param  list<string>  $values  What it is given.
     * @param  string  $currency  The organization's currency.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or a record named is not there.
     * @throws \LogicException When the write is not one of those above.
     */
    public static function run(string $write, array $values, string $currency, string $gate): void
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
        $handler = new RecordingPaidLineHandler;
        // The billing part's own handler of a membership's term is set aside for the recording one.
        $app->instance(PaidLineHandlers::class, new PaidLineHandlers);
        $app->make(PaidLineHandlers::class)->register(InvoiceLineType::MembershipTerm, static fn (): RecordingPaidLineHandler => $handler);
        $ledger = $app->make(Ledger::class);
        $reader = $app->make(LedgerReader::class);

        $act = match ($write) {
            'raise' => self::raising($ledger, self::person($values[0]), $values[1], $values[2], $currency),
            'pay' => self::paying($ledger, $reader, self::person($values[0]), $values[1], $values[2], $values[3], (int) $values[4], $currency, $handler),
            'confirm' => self::confirming($ledger, $reader, $values[0], self::person($values[1])),
            'merge' => self::merging($app->make(PersonMerger::class), self::person($values[0]), self::person($values[1])),
            'release' => self::releasing($ledger, $values[0], self::person($values[1])),
            default => throw new \LogicException("No such write: {$write}."),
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
     * Raise one fee of 800 under an origin key.
     *
     * @param  Ledger  $ledger  The writer.
     * @param  Person  $payer  The payer.
     * @param  string  $originKey  The origin key.
     * @param  string  $dueOn  The due day, `Y-m-d`.
     * @param  string  $currency  The currency.
     * @return \Closure(): string The write, answering what it prints.
     */
    private static function raising(Ledger $ledger, Person $payer, string $originKey, string $dueOn, string $currency): \Closure
    {
        $line = new PricedLine(new DueItem(InvoiceLineType::Fee, $payer->public_id, 'A fee', new Money(800, $currency)));

        return static function () use ($ledger, $payer, $originKey, $dueOn, $line): string {
            $invoice = $ledger->raise(new NewInvoice($payer, LedgerInvoiceType::Renewal, [$line], $dueOn, originKey: $originKey));

            return $invoice instanceof Invoice ? $invoice->public_id : $invoice->code->value;
        };
    }

    /**
     * Pay an invoice's lines that charge.
     *
     * @param  Ledger  $ledger  The writer.
     * @param  LedgerReader  $reader  The invoice and its lines.
     * @param  Person  $payer  The payer.
     * @param  string  $invoiceId  The invoice's public id.
     * @param  string  $reference  The payment's reference.
     * @param  string  $receivedOn  The day, `Y-m-d`.
     * @param  int  $amount  How much, in minor units.
     * @param  string  $currency  The currency.
     * @param  RecordingPaidLineHandler  $handler  The handler of a membership term's line.
     * @return \Closure(): string The write, answering what it prints.
     *
     * @throws \RuntimeException When the invoice is not there.
     */
    private static function paying(Ledger $ledger, LedgerReader $reader, Person $payer, string $invoiceId, string $reference, string $receivedOn, int $amount, string $currency, RecordingPaidLineHandler $handler): \Closure
    {
        $invoice = $reader->invoice($invoiceId) ?? throw new \RuntimeException('No such invoice.');
        $lines = array_values(array_filter($reader->linesOf($invoice), static fn (InvoiceLine $line): bool => $line->amount > 0));

        return static function () use ($ledger, $payer, $reference, $receivedOn, $amount, $currency, $lines, $handler): string {
            $payment = $ledger->recordPayment(new NewPayment($payer, new Money($amount, $currency), LedgerPaymentMethod::Plugin, $reference, $receivedOn, $lines));

            return $payment instanceof Payment ? 'handled '.count($handler->paid) : $payment->code->value;
        };
    }

    /**
     * Confirm a payout order.
     *
     * @param  Ledger  $ledger  The writer.
     * @param  LedgerReader  $reader  The order.
     * @param  string  $orderId  The order's public id.
     * @param  Person  $admin  Who confirms it.
     * @return \Closure(): string The write, answering what it prints.
     *
     * @throws \RuntimeException When the order is not there.
     */
    private static function confirming(Ledger $ledger, LedgerReader $reader, string $orderId, Person $admin): \Closure
    {
        $order = $reader->payoutOrder($orderId) ?? throw new \RuntimeException('No such payout order.');

        return static function () use ($ledger, $order, $admin): string {
            $payout = $ledger->confirmPayout($order, ActedBy::person($admin));

            return $payout instanceof CreditPayout ? $payout->public_id : $payout->code->value;
        };
    }

    /**
     * Merge one person into another.
     *
     * @param  PersonMerger  $merger  The merge.
     * @param  Person  $kept  The person kept.
     * @param  Person  $merged  The person merged away.
     * @return \Closure(): string The write, answering what it prints.
     */
    private static function merging(PersonMerger $merger, Person $kept, Person $merged): \Closure
    {
        return static function () use ($merger, $kept, $merged): string {
            $answer = $merger->merge($kept, $merged);

            return $answer instanceof Refusal ? $answer->code->value : 'merged';
        };
    }

    /**
     * Release a payment's credit awaiting a decision.
     *
     * @param  Ledger  $ledger  The writer.
     * @param  string  $paymentId  The payment's public id.
     * @param  Person  $admin  Who releases it.
     * @return \Closure(): string The write, answering what it prints.
     *
     * @throws \RuntimeException When the payment is not there.
     */
    private static function releasing(Ledger $ledger, string $paymentId, Person $admin): \Closure
    {
        $payment = (new Payment)->newQuery()->where('public_id', $paymentId)->first() ?? throw new \RuntimeException('No such payment.');

        return static function () use ($ledger, $payment, $admin): string {
            $release = $ledger->releaseCredit($payment, 'The payer may spend it.', ActedBy::person($admin));

            return match (true) {
                $release instanceof CreditRelease => $release->public_id,
                $release instanceof Refusal => $release->code->value,
                default => 'nothing',
            };
        };
    }

    /**
     * A person, by public id, as the write reads them before it waits.
     *
     * @param  string  $publicId  The id.
     *
     * @throws \RuntimeException When nobody has it.
     */
    private static function person(string $publicId): Person
    {
        return (new Person)->newQuery()->where('public_id', $publicId)->first() ?? throw new \RuntimeException('No such person.');
    }
}
