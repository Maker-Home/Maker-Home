<?php

declare(strict_types=1);

namespace Tests\Support\Memberships;

use App\Contracts\ActorContext;
use App\Contracts\Capabilities\PaymentRefund;
use App\Contracts\Capabilities\SavedPaymentMethod;
use App\Contracts\NamedLock;
use App\Contracts\SettingsReader;
use App\Enums\Integrations\PaymentMethodType;
use App\Enums\Integrations\PaymentStatus;
use App\Enums\Ledger\LedgerAdjustmentType;
use App\Enums\Memberships\PlanChangeTimeframe;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\Payment;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPlanChange;
use App\Models\Memberships\Plan;
use App\Models\PaymentReports\RefundOrder;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Billing\BillingSchedule;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Services\Ledger\Ledger;
use App\Services\Memberships\MembershipDays;
use App\Services\Memberships\MembershipPlanChanges;
use App\Services\PaymentReports\RefundOrders;
use App\Services\PaymentReports\RefundWorker;
use App\Services\Payments\ChargeWorker;
use App\Support\ActedBy;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use App\Support\SettingDeclarations;
use App\Support\System\SystemSettings;
use Carbon\Carbon;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Foundation\Application;
use Psr\Log\LoggerInterface;
use Tests\Support\FakeActorContext;
use Tests\Support\Integrations\FakePaymentGateway;
use Tests\Support\Payments\GivenPaymentPluginUses;
use Tests\Support\StaticSettings;

/**
 * A process of its own that does one piece of the work of a move down made now at the same moment as
 * others, for the tests of work sent together (docs/design.md PAY-41, PAY-10, PAY-16): several run together
 * against the run's database, each booting the application afresh, reading the test's own plugin folders
 * and set to the test's moment, so their writes truly meet. Started as `php -r`; once booted and once it has
 * read the records it names, it says `ready` on a line of its own and waits at the gate, a session lock the
 * test holds, then works and prints its answer on one line. An exception is left to end the process with
 * its message, which the test reads as a failure.
 *
 * The work, each with what it is given and what it prints:
 * - `moveDownNow` (membership, admin, plan, refund amount): the admin moves the membership down to the plan
 *   now with that refund, and prints the refund order's public id, `none`, or the refusal's code.
 * - `moveUpNow` (membership, admin, plan): the admin moves the membership up to the plan now, which orders
 *   a charge of the payer's saved method, and prints the charge's public id, `none`, or the refusal's code.
 * - `orderRefund` (payment, admin, amount, and a line or none): the admin orders and confirms an ordinary
 *   refund of the payment in one transaction, the whole amount of the line where one is named, and prints
 *   `ordered`, or the refusal's code.
 * - `confirmRefund` (order, admin): the admin confirms a refund order, and prints `confirmed`, or the
 *   refusal's code.
 * - `recordExternalRefund` (payment, admin, line, amount): the admin records that much of the line as given
 *   back of the payment outside the system, and prints `recorded`, or the refusal's code.
 * - `carryOutRefund` (order): works the refund as the worker's job does, over a fake payment company of its
 *   own that has given the money back, and prints `worked`.
 * - `spendCredit` (invoice): spends the payer's credit on the invoice as a billing run does, and prints
 *   what it spent, or the refusal's code.
 * - `voidLine` (line, amount): an admin voids that much of the line, and prints `voided`, or the refusal's
 *   code.
 * - `bill` (payer, day): the billing schedule bills the payer's account for the day, as the hour's job does,
 *   and prints `charged`, `billed`, or the refusal's code.
 * - `carryOutCharge` (charge, token): works the charge as the worker's job does, over a fake payment company
 *   of its own that holds the saved method's token and takes the charge, or, for an empty token, holds no
 *   method and fails it, and prints `worked`.
 */
final class ConcurrentPlanChangeRefund
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $work  One of the pieces of work above.
     * @param  list<string>  $values  What it is given, in the order above.
     * @param  string  $currency  The organization's currency the test charges in.
     * @param  string  $folders  The test's own plugin folders.
     * @param  string  $moment  The test's moment, ISO 8601.
     * @param  string  $gate  The session lock to wait at.
     */
    public static function command(string $work, array $values, string $currency, string $folders, string $moment, string $gate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.implode(', ', array_map(static fn (string|array $value): string => var_export($value, true), [$work, $values, $currency, $folders, $moment, $gate])).');';
    }

    /**
     * Boot the application, read what the work names, wait at the gate and work.
     *
     * @param  string  $work  One of the pieces of work above.
     * @param  list<string>  $values  What it is given.
     * @param  string  $currency  The organization's currency.
     * @param  string  $folders  The test's own plugin folders.
     * @param  string  $moment  The test's moment.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or a record named is not there.
     * @throws \LogicException When the work is not one of those above.
     */
    public static function run(string $work, array $values, string $currency, string $folders, string $moment, string $gate): void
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
        $app->instance(SettingsReader::class, $given = new StaticSettings($settings));
        $app->instance(PluginFolders::class, new PluginFolders([$folders, dirname(__DIR__).'/Integrations/Plugins'], $app->make(LoggerInterface::class)));
        GivenPaymentPluginUses::giveEveryPluginInUse($given, $app->make(PluginRegistry::class));
        $provider = new FakePaymentGateway;
        $app->instance(FakePaymentGateway::class, $provider);
        $act = match ($work) {
            'moveDownNow' => self::movingDown($app, $values[0], $values[1], $values[2], (int) $values[3], $currency),
            'moveUpNow' => self::movingUp($app, $values[0], $values[1], $values[2]),
            'orderRefund' => self::ordering($app, $values[0], $values[1], (int) $values[2], $currency, $values[3] ?? null),
            'confirmRefund' => self::confirming($app, $values[0], $values[1]),
            'recordExternalRefund' => self::recordingOutside($app, $values[0], $values[1], $values[2], (int) $values[3], $currency),
            'carryOutRefund' => self::carrying($app, $provider, $values[0]),
            'spendCredit' => self::spending($app, $values[0]),
            'voidLine' => self::voiding($app, $values[0], (int) $values[1]),
            'bill' => self::billing($app, $values[0], $values[1]),
            'carryOutCharge' => self::charging($app, $provider, $values[0], $values[1]),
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
     * Move a membership down now, as an admin, with a refund.
     *
     * @param  Application  $app  The application.
     * @param  string  $membershipId  The membership's public id.
     * @param  string  $adminId  The admin's public id.
     * @param  string  $planId  The plan's public id.
     * @param  int  $refund  The refund, in minor units.
     * @param  string  $currency  Its currency.
     * @return \Closure(): string The work, answering what it prints.
     *
     * @throws \RuntimeException When a record is not there.
     */
    private static function movingDown(Application $app, string $membershipId, string $adminId, string $planId, int $refund, string $currency): \Closure
    {
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
        $membership = (new Membership)->newQuery()->where('public_id', $membershipId)->first() ?? throw new \RuntimeException('No such membership.');
        $plan = (new Plan)->newQuery()->where('public_id', $planId)->first() ?? throw new \RuntimeException('No such plan.');
        $admin = self::person($adminId);
        $changes = $app->make(MembershipPlanChanges::class);
        $today = $app->make(MembershipDays::class)->today();

        return static function () use ($changes, $membership, $plan, $admin, $refund, $currency, $today): string {
            $result = $changes->change($membership, $plan, PlanChangeTimeframe::Now, $today, new Money($refund, $currency), ShownPlanChange::of($changes, $membership, $plan, PlanChangeTimeframe::Now), ActedBy::person($admin), true, true);
            if ($result instanceof Refusal) {
                return $result->code->value;
            }
            $order = (new MembershipPlanChange)->newQuery()->whereKey($result->id)->value('refund_order_id');

            return $order === null ? 'none' : (string) (new RefundOrder)->newQuery()->whereKey($order)->value('public_id');
        };
    }

    /**
     * Move a membership up now, as an admin, which charges the payer's saved method.
     *
     * @param  Application  $app  The application.
     * @param  string  $membershipId  The membership's public id.
     * @param  string  $adminId  The admin's public id.
     * @param  string  $planId  The plan's public id.
     * @return \Closure(): string The work, answering what it prints.
     *
     * @throws \RuntimeException When a record is not there.
     */
    private static function movingUp(Application $app, string $membershipId, string $adminId, string $planId): \Closure
    {
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
        $membership = (new Membership)->newQuery()->where('public_id', $membershipId)->first() ?? throw new \RuntimeException('No such membership.');
        $plan = (new Plan)->newQuery()->where('public_id', $planId)->first() ?? throw new \RuntimeException('No such plan.');
        $admin = self::person($adminId);
        $changes = $app->make(MembershipPlanChanges::class);
        $today = $app->make(MembershipDays::class)->today();
        // What the preview shows before the race, as the admin's review page drew it.
        $shown = ShownPlanChange::of($changes, $membership, $plan, null);

        return static function () use ($changes, $membership, $plan, $admin, $today, $shown): string {
            $result = $changes->change($membership, $plan, null, $today, null, $shown, ActedBy::person($admin), true, true);
            if ($result instanceof Refusal) {
                return $result->code->value;
            }
            $charge = (new MembershipPlanChange)->newQuery()->whereKey($result->id)->value('charge_id');

            return $charge === null ? 'none' : (string) (new Charge)->newQuery()->whereKey($charge)->value('public_id');
        };
    }

    /**
     * Order and confirm an ordinary refund of a payment, as an admin.
     *
     * @param  Application  $app  The application.
     * @param  string  $paymentId  The payment's public id.
     * @param  string  $adminId  The admin's public id.
     * @param  int  $amount  What goes back, in minor units.
     * @param  string  $currency  Its currency.
     * @param  ?string  $lineId  The public id of the line the whole amount goes back of; null to spread it.
     * @return \Closure(): string The work, answering what it prints.
     *
     * @throws \RuntimeException When a record is not there.
     */
    private static function ordering(Application $app, string $paymentId, string $adminId, int $amount, string $currency, ?string $lineId = null): \Closure
    {
        $lines = $lineId === null ? null : [['lineId' => $lineId, 'amount' => $amount]];
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
        $payment = (new Payment)->newQuery()->where('public_id', $paymentId)->first() ?? throw new \RuntimeException('No such payment.');
        $admin = self::person($adminId);
        $orders = $app->make(RefundOrders::class);
        $database = $app->make(ConnectionInterface::class);

        return static function () use ($orders, $database, $payment, $admin, $amount, $currency, $lines): string {
            return $database->transaction(static function () use ($orders, $payment, $admin, $amount, $currency, $lines): string {
                $order = $orders->order($payment, new Money($amount, $currency), $lines, 'An ordinary refund.', ActedBy::person($admin));
                $confirmed = $order instanceof Refusal ? $order : $orders->confirm($order, ActedBy::person($admin));

                return $confirmed instanceof Refusal ? $confirmed->code->value : 'ordered';
            });
        };
    }

    /**
     * Confirm a refund order, as an admin.
     *
     * @param  Application  $app  The application.
     * @param  string  $orderId  The order's public id.
     * @param  string  $adminId  The admin's public id.
     * @return \Closure(): string The work, answering what it prints.
     *
     * @throws \RuntimeException When a record is not there.
     */
    private static function confirming(Application $app, string $orderId, string $adminId): \Closure
    {
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
        $order = (new RefundOrder)->newQuery()->where('public_id', $orderId)->first() ?? throw new \RuntimeException('No such refund order.');
        $admin = self::person($adminId);
        $orders = $app->make(RefundOrders::class);
        $database = $app->make(ConnectionInterface::class);

        return static function () use ($orders, $database, $order, $admin): string {
            return $database->transaction(static function () use ($orders, $order, $admin): string {
                $confirmed = $orders->confirm($order, ActedBy::person($admin));

                return $confirmed instanceof Refusal ? $confirmed->code->value : 'confirmed';
            });
        };
    }

    /**
     * Record part of a line as given back of a payment outside the system, as an admin.
     *
     * @param  Application  $app  The application.
     * @param  string  $paymentId  The payment's public id.
     * @param  string  $adminId  The admin's public id.
     * @param  string  $lineId  The line's public id.
     * @param  int  $amount  What went back of it, in minor units.
     * @param  string  $currency  Its currency.
     * @return \Closure(): string The work, answering what it prints.
     *
     * @throws \RuntimeException When a record is not there.
     */
    private static function recordingOutside(Application $app, string $paymentId, string $adminId, string $lineId, int $amount, string $currency): \Closure
    {
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
        $payment = (new Payment)->newQuery()->where('public_id', $paymentId)->first() ?? throw new \RuntimeException('No such payment.');
        $admin = self::person($adminId);
        $ledger = $app->make(Ledger::class);
        $day = $app->make(MembershipDays::class)->today();

        return static function () use ($ledger, $payment, $admin, $lineId, $amount, $currency, $day): string {
            $recorded = $ledger->recordExternalRefund($payment, new Money($amount, $currency), $day, 'Given back by check.', null, ActedBy::person($admin), [['lineId' => $lineId, 'amount' => $amount]]);

            return $recorded instanceof Refusal ? $recorded->code->value : 'recorded';
        };
    }

    /**
     * Work a refund as the worker's job does, the company having given the money back.
     *
     * @param  Application  $app  The application.
     * @param  FakePaymentGateway  $provider  Its own fake company.
     * @param  string  $orderId  The order's public id.
     * @return \Closure(): string The work, answering what it prints.
     *
     * @throws \RuntimeException When the order is not there.
     */
    private static function carrying(Application $app, FakePaymentGateway $provider, string $orderId): \Closure
    {
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::job('queuedJob:payments')));
        $order = (new RefundOrder)->newQuery()->where('public_id', $orderId)->first() ?? throw new \RuntimeException('No such refund order.');
        $provider->refunds[$orderId] = new PaymentRefund($orderId, 'fake-re-'.$orderId, PaymentStatus::Succeeded, null, new Money($order->amount, $order->currency), new \DateTimeImmutable);
        $worker = $app->make(RefundWorker::class);

        return static function () use ($worker, $orderId): string {
            $worker->carryOut($orderId);

            return 'worked';
        };
    }

    /**
     * Spend the payer's credit on an invoice, as a billing run does.
     *
     * @param  Application  $app  The application.
     * @param  string  $invoiceId  The invoice's public id.
     * @return \Closure(): string The work, answering what it prints.
     *
     * @throws \RuntimeException When the invoice is not there.
     */
    private static function spending(Application $app, string $invoiceId): \Closure
    {
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::job('queuedJob:billing')));
        $invoice = (new Invoice)->newQuery()->where('public_id', $invoiceId)->first() ?? throw new \RuntimeException('No such invoice.');
        $ledger = $app->make(Ledger::class);

        return static function () use ($ledger, $invoice): string {
            $spent = $ledger->spendCredit($invoice);

            return $spent instanceof Refusal ? $spent->code->value : (string) $spent;
        };
    }

    /**
     * Void part or all of a line, as an admin does.
     *
     * @param  Application  $app  The application.
     * @param  string  $lineId  The line's public id.
     * @param  int  $amount  How much, in minor units.
     * @return \Closure(): string The work, answering what it prints.
     *
     * @throws \RuntimeException When the line is not there.
     */
    private static function voiding(Application $app, string $lineId, int $amount): \Closure
    {
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
        $line = (new InvoiceLine)->newQuery()->where('public_id', $lineId)->first() ?? throw new \RuntimeException('No such line.');
        $invoice = (new Invoice)->newQuery()->whereKey($line->invoice_id)->first() ?? throw new \RuntimeException('No such invoice.');
        $ledger = $app->make(Ledger::class);

        return static function () use ($ledger, $invoice, $line, $amount): string {
            $voided = $ledger->adjust($invoice, $line, LedgerAdjustmentType::Void, $amount, 'A void sent with other work.', ActedBy::system());

            return $voided instanceof Refusal ? $voided->code->value : 'voided';
        };
    }

    /**
     * Bill a payer's account for a day, as the hour's job does.
     *
     * @param  Application  $app  The application.
     * @param  string  $payerId  The payer's public id.
     * @param  string  $day  The day, `Y-m-d`.
     * @return \Closure(): string The work, answering what it prints.
     *
     * @throws \RuntimeException When the payer is not there.
     */
    private static function billing(Application $app, string $payerId, string $day): \Closure
    {
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::job('queuedJob:billing')));
        $payer = self::person($payerId);
        $schedule = $app->make(BillingSchedule::class);

        return static function () use ($schedule, $payer, $day): string {
            $run = $schedule->run($payer, $day);
            if ($run instanceof Refusal) {
                return $run->code->value;
            }

            return $run->charge === null ? 'billed' : 'charged';
        };
    }

    /**
     * Work a charge as the worker's job does, the company taking it, or failing it where it holds no method.
     *
     * @param  Application  $app  The application.
     * @param  FakePaymentGateway  $provider  Its own fake company.
     * @param  string  $chargeId  The charge's public id.
     * @param  string  $token  The token its method has, which the company holds; empty for none.
     * @return \Closure(): string The work, answering what it prints.
     */
    private static function charging(Application $app, FakePaymentGateway $provider, string $chargeId, #[\SensitiveParameter] string $token): \Closure
    {
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::job('queuedJob:payments')));
        if ($token !== '') {
            $provider->methods[$token] = new SavedPaymentMethod($token, PaymentMethodType::Card, 'Fake', '4242', 12, (int) date('Y') + 3);
        }
        $worker = $app->make(ChargeWorker::class);

        return static function () use ($worker, $chargeId): string {
            $worker->carryOut($chargeId);

            return 'worked';
        };
    }

    /**
     * A person by public id.
     *
     * @param  string  $publicId  The person's public id.
     *
     * @throws \RuntimeException When there is none.
     */
    private static function person(string $publicId): Person
    {
        return (new Person)->newQuery()->where('public_id', $publicId)->first() ?? throw new \RuntimeException('No such person.');
    }
}
