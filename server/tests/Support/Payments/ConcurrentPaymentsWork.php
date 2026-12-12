<?php

declare(strict_types=1);

namespace Tests\Support\Payments;

use App\Contracts\ActorContext;
use App\Contracts\Capabilities\PaymentCharge;
use App\Contracts\Capabilities\SavedPaymentMethod;
use App\Contracts\NamedLock;
use App\Contracts\People\HouseholdRepository;
use App\Contracts\People\PersonMerger;
use App\Contracts\SettingsReader;
use App\Enums\Integrations\PaymentMethodType;
use App\Enums\Integrations\PaymentStatus;
use App\Enums\Ledger\LedgerAdjustmentType;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Enums\Memberships\PlanChangeTimeframe;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\Payment;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\PaymentReports\RefundOrder;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Integrations\PluginFolders;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Services\Memberships\MembershipDays;
use App\Services\Memberships\MembershipPlanChanges;
use App\Services\PaymentReports\RefundOrders;
use App\Services\PaymentReports\RefundWorker;
use App\Services\Payments\Charger;
use App\Services\Payments\ChargeWorker;
use App\Support\ActedBy;
use App\Support\Ledger\NewPayment;
use App\Support\Memberships\Money;
use App\Support\Payments\ChargeOrder;
use App\Support\Refusal;
use App\Support\SettingDeclarations;
use App\Support\System\SystemSettings;
use Illuminate\Contracts\Console\Kernel as ConsoleKernel;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Foundation\Application;
use Psr\Log\LoggerInterface;
use Tests\Support\FakeActorContext;
use Tests\Support\Integrations\FakePaymentGateway;
use Tests\Support\Memberships\ShownPlanChange;
use Tests\Support\StaticSettings;

/**
 * A process of its own that does one piece of the payments part's work at the same moment as others, for
 * the tests of work sent together: several run together against the run's database, each booting the
 * application afresh and reading the test's own plugin folders, so their work truly meets. Started as
 * `php -r` with the run's environment and the organization's currency the test charges in; once booted and once it has read the records it names, it says
 * `ready` on a line of its own and waits at the gate, a session lock the test holds, then works and
 * prints its answer on one line.
 *
 * The work, each with what it is given and what it prints:
 * - `order` (invoice): orders a charge of the invoice's lines that charge, made with the payer there, in a
 *   transaction of its own, and prints the charge's public id, or the refusal's code.
 * - `merge` (kept, merged): merges the second person into the first, and prints `merged`, or the
 *   refusal's code.
 * - `carryOut` (charge, token): works the charge as the worker's job does, over a fake payment company
 *   of its own that holds the token, and prints `taken ` and how many times its company took the charge.
 * - `changePayer` (household, payer): makes the person the household's payer, and prints `changed`, or
 *   the refusal's code.
 * - `recordCharge` (payer, reference, amount, line, part): records a charge's payment of one line as the
 *   worker does, paying the line up to its part with the rest awaiting a decision, and prints the
 *   payment's public id, or the refusal's code.
 * - `carryOutTaken` (charge, token): as `carryOut`, over a company that took the charge already and whose
 *   answer was lost, so the worker finds it taken when it reads it.
 * - `settleByHand` (charge, company's id, day): settles a stuck charge by hand as taken, in the
 *   operation's transaction as a person, and prints the charge's state, or the refusal's code.
 * - `carryOutRefund` (order): works a refund as the worker's job does, over a fake payment company of its
 *   own that holds no charge, so the company refuses it and it fails, and prints the order's state.
 * - `release` (payment, admin): releases the payment's credit awaiting a decision as the admin, and prints
 *   `released`, `nothing` where nothing awaits, or the refusal's code.
 * - `orderRefund` (payment, admin, amount): orders and confirms a refund of the amount, naming no lines, as
 *   the admin, and prints the order's public id, or the refusal's code.
 * - `changePlan` (membership): asks, as its holder, to change the membership to the plan it is on at the
 *   end of its term, and prints `changed`, or the refusal's code.
 * - `void` (invoice, line, admin): voids the whole of the line as the admin, and prints `voided`, or the
 *   refusal's code.
 */
final class ConcurrentPaymentsWork
{
    /**
     * The `php -r` code that starts one.
     *
     * @param  string  $work  One of the pieces of work above.
     * @param  list<string>  $values  What it is given, in the order above.
     * @param  string  $currency  The organization's currency the test charges in.
     * @param  string  $folders  The test's own plugin folders.
     * @param  string  $gate  The session lock to wait at.
     */
    public static function command(string $work, array $values, string $currency, string $folders, string $gate): string
    {
        return 'require "vendor/autoload.php"; '
            .'\\'.self::class.'::run('.implode(', ', array_map(static fn (string|array $value): string => var_export($value, true), [$work, $values, $currency, $folders, $gate])).');';
    }

    /**
     * Boot the application, read what the work names, wait at the gate and work.
     *
     * @param  string  $work  One of the pieces of work above.
     * @param  list<string>  $values  What it is given.
     * @param  string  $currency  The organization's currency.
     * @param  string  $folders  The test's own plugin folders.
     * @param  string  $gate  The session lock to wait at.
     *
     * @throws \RuntimeException When the gate did not open within a minute, or a record named is not there.
     * @throws \LogicException When the work is not one of those above.
     */
    public static function run(string $work, array $values, string $currency, string $folders, string $gate): void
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
        $provider = new FakePaymentGateway;
        $app->instance(FakePaymentGateway::class, $provider);
        $act = match ($work) {
            'order' => self::ordering($app, $values[0]),
            'merge' => self::merging($app, $values[0], $values[1]),
            'carryOut' => self::carrying($app, $provider, $values[0], $values[1]),
            'carryOutTaken' => self::carrying($app, $provider, $values[0], $values[1], true),
            'changePayer' => self::changingPayer($app, $values[0], $values[1]),
            'recordCharge' => self::recordingCharge($app, $values),
            'settleByHand' => self::settlingByHand($app, $values[0], $values[1], $values[2]),
            'carryOutRefund' => self::carryingOutRefund($app, $values[0]),
            'release' => self::releasing($app, $values[0], $values[1]),
            'orderRefund' => self::orderingRefund($app, $values[0], $values[1], (int) $values[2]),
            'changePlan' => self::changingPlan($app, $values[0]),
            'void' => self::voiding($app, $values[0], $values[1], $values[2]),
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
     * Order a charge of an invoice, made with the payer there.
     *
     * @param  Application  $app  The application.
     * @param  string  $invoiceId  The invoice's public id.
     * @return \Closure(): string The work, answering what it prints.
     *
     * @throws \RuntimeException When the invoice is not there.
     */
    private static function ordering(Application $app, string $invoiceId): \Closure
    {
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
        $invoice = (new Invoice)->newQuery()->where('public_id', $invoiceId)->first() ?? throw new \RuntimeException('No such invoice.');
        $ledger = $app->make(LedgerReader::class);
        $payer = $ledger->view($invoice)->payer;
        $lines = array_values(array_filter($ledger->linesOf($invoice), static fn (InvoiceLine $line): bool => $line->amount > 0));
        $charger = $app->make(Charger::class);
        $database = $app->make(ConnectionInterface::class);

        return static function () use ($charger, $database, $payer, $lines): string {
            $result = $database->transaction(static fn (): Charge|Refusal => $charger->chargeSavedPaymentMethod(new ChargeOrder($payer, $lines, PaymentsChargeOrigin::InvoicePayment, 'Invoice', true)));

            return $result instanceof Refusal ? $result->code->value : $result->public_id;
        };
    }

    /**
     * Merge one person into another.
     *
     * @param  Application  $app  The application.
     * @param  string  $keptId  The person kept's public id.
     * @param  string  $mergedId  The person merged away's public id.
     * @return \Closure(): string The work, answering what it prints.
     */
    private static function merging(Application $app, string $keptId, string $mergedId): \Closure
    {
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
        $merger = $app->make(PersonMerger::class);
        [$kept, $merged] = [self::person($keptId), self::person($mergedId)];

        return static function () use ($merger, $kept, $merged): string {
            $result = $merger->merge($kept, $merged);

            return $result instanceof Refusal ? $result->code->value : 'merged';
        };
    }

    /**
     * Work a charge as the worker's job does.
     *
     * @param  Application  $app  The application.
     * @param  FakePaymentGateway  $provider  Its own fake company.
     * @param  string  $chargeId  The charge's public id.
     * @param  string  $token  The token its method has, which the company holds.
     * @param  bool  $taken  Whether the company took the charge already, its answer lost.
     * @return \Closure(): string The work, answering what it prints.
     */
    private static function carrying(Application $app, FakePaymentGateway $provider, string $chargeId, #[\SensitiveParameter] string $token, bool $taken = false): \Closure
    {
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::job('queuedJob:payments')));
        $provider->methods[$token] = new SavedPaymentMethod($token, PaymentMethodType::Card, 'Fake', '4242', 12, (int) date('Y') + 3);
        if ($taken) {
            $charge = (new Charge)->newQuery()->where('public_id', $chargeId)->first() ?? throw new \RuntimeException('No such charge.');
            $provider->charges[$chargeId] = new PaymentCharge($chargeId, 'fake-ch-'.$chargeId, PaymentStatus::Succeeded, null, new Money($charge->amount, $charge->currency), new \DateTimeImmutable, true);
        }
        $worker = $app->make(ChargeWorker::class);

        return static function () use ($worker, $provider, $chargeId): string {
            $worker->carryOut($chargeId);

            return 'taken '.($provider->taken[$chargeId] ?? 0);
        };
    }

    /**
     * Record a charge's payment of one line as the worker does: the line paid up to its part, the rest
     * awaiting a decision.
     *
     * @param  Application  $app  The application.
     * @param  list<string>  $values  The payer's public id, the reference, the amount in minor units, the line's public id and its part.
     * @return \Closure(): string The work, answering what it prints.
     *
     * @throws \RuntimeException When the line is not there.
     */
    private static function recordingCharge(Application $app, array $values): \Closure
    {
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::job('queuedJob:payments')));
        [$payerId, $reference, $amount, $lineId, $part] = $values;
        $payer = self::person($payerId);
        $line = (new InvoiceLine)->newQuery()->where('public_id', $lineId)->first() ?? throw new \RuntimeException('No such line.');
        $ledger = $app->make(Ledger::class);
        $currency = $app->make(LedgerReader::class)->currency();
        $day = $app->make(MembershipDays::class)->today();

        return static function () use ($ledger, $payer, $reference, $amount, $line, $part, $currency, $day): string {
            $result = $ledger->recordPayment(new NewPayment($payer, new Money((int) $amount, $currency), LedgerPaymentMethod::Plugin, $reference, $day, [$line], pluginId: 'racing', upTo: [$line->id => (int) $part], restAwaitsDecision: true));

            return $result instanceof Refusal ? $result->code->value : $result->public_id;
        };
    }

    /**
     * Settle a stuck charge by hand as taken, as the operation does.
     *
     * @param  Application  $app  The application.
     * @param  string  $chargeId  The charge's public id.
     * @param  string  $providerReference  The company's own id for it.
     * @param  string  $day  The day it was taken, `Y-m-d`.
     * @return \Closure(): string The work, answering what it prints.
     *
     * @throws \RuntimeException When the charge is not there.
     */
    private static function settlingByHand(Application $app, string $chargeId, string $providerReference, string $day): \Closure
    {
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
        $charge = (new Charge)->newQuery()->where('public_id', $chargeId)->first() ?? throw new \RuntimeException('No such charge.');
        $worker = $app->make(ChargeWorker::class);
        $database = $app->make(ConnectionInterface::class);

        return static function () use ($worker, $database, $charge, $providerReference, $day): string {
            $result = $database->transaction(static fn (): Charge|Refusal => $worker->settleByHand($charge, $providerReference, $day));

            return $result instanceof Refusal ? $result->code->value : $result->state->value;
        };
    }

    /**
     * Work a refund as the worker's job does, over a company that holds no charge.
     *
     * @param  Application  $app  The application.
     * @param  string  $orderId  The order's public id.
     * @return \Closure(): string The work, answering what it prints.
     */
    private static function carryingOutRefund(Application $app, string $orderId): \Closure
    {
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::job('queuedJob:payments')));
        $worker = $app->make(RefundWorker::class);

        return static function () use ($worker, $orderId): string {
            $worker->carryOut($orderId);

            return (new RefundOrder)->newQuery()->where('public_id', $orderId)->firstOrFail()->state->value;
        };
    }

    /**
     * Release a payment's credit awaiting a decision as an admin.
     *
     * @param  Application  $app  The application.
     * @param  string  $paymentId  The payment's public id.
     * @param  string  $adminId  The admin's public id.
     * @return \Closure(): string The work, answering what it prints.
     */
    private static function releasing(Application $app, string $paymentId, string $adminId): \Closure
    {
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
        $payment = self::payment($paymentId);
        $admin = self::person($adminId);
        $ledger = $app->make(Ledger::class);

        return static function () use ($ledger, $payment, $admin): string {
            $result = $ledger->releaseCredit($payment, 'Keep it.', ActedBy::person($admin));

            return match (true) {
                $result instanceof Refusal => $result->code->value,
                $result === null => 'nothing',
                default => 'released',
            };
        };
    }

    /**
     * Order and confirm a refund naming no lines as an admin.
     *
     * @param  Application  $app  The application.
     * @param  string  $paymentId  The payment's public id.
     * @param  string  $adminId  The admin's public id.
     * @param  int  $amount  What goes back, in minor units.
     * @return \Closure(): string The work, answering what it prints.
     */
    private static function orderingRefund(Application $app, string $paymentId, string $adminId, int $amount): \Closure
    {
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
        $payment = self::payment($paymentId);
        $by = ActedBy::person(self::person($adminId));
        $orders = $app->make(RefundOrders::class);

        return static function () use ($orders, $payment, $by, $amount): string {
            $order = $orders->order($payment, new Money($amount, $payment->currency), null, 'The treasurer refunds it.', $by);
            $confirmed = $order instanceof Refusal ? $order : $orders->confirm($order, $by);

            return $confirmed instanceof Refusal ? $confirmed->code->value : $confirmed->public_id;
        };
    }

    /**
     * Ask, as its holder, to change a membership to the plan it is on, at the end of its term.
     *
     * @param  Application  $app  The application.
     * @param  string  $membershipId  The membership's public id.
     * @return \Closure(): string The work, answering what it prints.
     *
     * @throws \RuntimeException When the membership is not there.
     */
    private static function changingPlan(Application $app, string $membershipId): \Closure
    {
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
        $membership = (new Membership)->newQuery()->where('public_id', $membershipId)->first() ?? throw new \RuntimeException('No such membership.');
        $plan = (new Plan)->newQuery()->whereKey($membership->plan_id)->firstOrFail();
        $holder = (new Person)->newQuery()->whereKey($membership->person_id)->firstOrFail();
        $changes = $app->make(MembershipPlanChanges::class);
        $day = $app->make(MembershipDays::class)->today();

        return static function () use ($changes, $membership, $plan, $holder, $day): string {
            $shown = ShownPlanChange::of($changes, $membership, $plan, PlanChangeTimeframe::TermEnd);
            $result = $changes->change($membership, $plan, PlanChangeTimeframe::TermEnd, $day, null, $shown, ActedBy::person($holder), true, true);

            return $result instanceof Refusal ? $result->code->value : 'changed';
        };
    }

    /**
     * Void the whole of a line as an admin.
     *
     * @param  Application  $app  The application.
     * @param  string  $invoiceId  The invoice's public id.
     * @param  string  $lineId  The line's public id.
     * @param  string  $adminId  The admin's public id.
     * @return \Closure(): string The work, answering what it prints.
     *
     * @throws \RuntimeException When the invoice or the line is not there.
     */
    private static function voiding(Application $app, string $invoiceId, string $lineId, string $adminId): \Closure
    {
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
        $invoice = (new Invoice)->newQuery()->where('public_id', $invoiceId)->first() ?? throw new \RuntimeException('No such invoice.');
        $line = (new InvoiceLine)->newQuery()->where('public_id', $lineId)->first() ?? throw new \RuntimeException('No such line.');
        $by = ActedBy::person(self::person($adminId));
        $ledger = $app->make(Ledger::class);
        $database = $app->make(ConnectionInterface::class);

        return static function () use ($ledger, $database, $invoice, $line, $by): string {
            $result = $database->transaction(static fn (): mixed => $ledger->adjust($invoice, $line, LedgerAdjustmentType::Void, $line->amount, 'Ended.', $by));

            return $result instanceof Refusal ? $result->code->value : 'voided';
        };
    }

    /**
     * A payment by public id.
     *
     * @param  string  $publicId  The payment's public id.
     *
     * @throws \RuntimeException When there is none.
     */
    private static function payment(string $publicId): Payment
    {
        return (new Payment)->newQuery()->where('public_id', $publicId)->first() ?? throw new \RuntimeException('No such payment.');
    }

    /**
     * Make a person a household's payer.
     *
     * @param  Application  $app  The application.
     * @param  string  $householdId  The household's public id.
     * @param  string  $payerId  The new payer's public id.
     * @return \Closure(): string The work, answering what it prints.
     *
     * @throws \RuntimeException When the household is not there.
     */
    private static function changingPayer(Application $app, string $householdId, string $payerId): \Closure
    {
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
        $households = $app->make(HouseholdRepository::class);
        $household = $households->find($householdId) ?? throw new \RuntimeException('No such household.');
        $payer = self::person($payerId);

        return static function () use ($households, $household, $payer): string {
            $result = $households->changePayer($household, $payer);

            return $result instanceof Refusal ? $result->code->value : 'changed';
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
