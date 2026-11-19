<?php

declare(strict_types=1);

namespace Tests\Support\Payments;

use App\Contracts\ActorContext;
use App\Contracts\Capabilities\PaymentSavedMethod;
use App\Contracts\NamedLock;
use App\Contracts\People\Households;
use App\Contracts\People\PersonMerger;
use App\Contracts\SettingsReader;
use App\Enums\Integrations\PaymentMethodType;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Services\Integrations\PluginFolders;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Services\Memberships\MembershipDays;
use App\Services\Payments\Charger;
use App\Services\Payments\ChargeWorker;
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
use Tests\Support\Integrations\FakePaymentCompany;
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
        $company = new FakePaymentCompany;
        $app->instance(FakePaymentCompany::class, $company);
        $act = match ($work) {
            'order' => self::ordering($app, $values[0]),
            'merge' => self::merging($app, $values[0], $values[1]),
            'carryOut' => self::carrying($app, $company, $values[0], $values[1]),
            'changePayer' => self::changingPayer($app, $values[0], $values[1]),
            'recordCharge' => self::recordingCharge($app, $values),
            default => throw new \LogicException("No such work: {$work}."),
        };
        $locks = $app->make(NamedLock::class);
        fwrite(STDOUT, "ready\n");
        fflush(STDOUT);
        if (! $locks->takeForSession($gate, 60.0)) {
            throw new \RuntimeException('The gate did not open.');
        }
        $locks->releaseSession($gate);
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
            $answer = $database->transaction(static fn (): Charge|Refusal => $charger->chargeSavedMethod(new ChargeOrder($payer, $lines, PaymentsChargeOrigin::InvoicePayment, 'Invoice', true)));

            return $answer instanceof Refusal ? $answer->code->value : $answer->public_id;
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
            $answer = $merger->merge($kept, $merged);

            return $answer instanceof Refusal ? $answer->code->value : 'merged';
        };
    }

    /**
     * Work a charge as the worker's job does.
     *
     * @param  Application  $app  The application.
     * @param  FakePaymentCompany  $company  Its own fake company.
     * @param  string  $chargeId  The charge's public id.
     * @param  string  $token  The token its method has, which the company holds.
     * @return \Closure(): string The work, answering what it prints.
     */
    private static function carrying(Application $app, FakePaymentCompany $company, string $chargeId, #[\SensitiveParameter] string $token): \Closure
    {
        $app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::job('queuedJob:payments')));
        $company->methods[$token] = new PaymentSavedMethod($token, PaymentMethodType::Card, 'Fake', '4242', 12, (int) date('Y') + 3);
        $worker = $app->make(ChargeWorker::class);

        return static function () use ($worker, $company, $chargeId): string {
            $worker->carryOut($chargeId);

            return 'taken '.($company->taken[$chargeId] ?? 0);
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
            $answer = $ledger->recordPayment(new NewPayment($payer, new Money((int) $amount, $currency), LedgerPaymentMethod::Plugin, $reference, $day, [$line], pluginId: 'racing', upTo: [$line->id => (int) $part], restAwaitsDecision: true));

            return $answer instanceof Refusal ? $answer->code->value : $answer->public_id;
        };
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
        $households = $app->make(Households::class);
        $household = $households->find($householdId) ?? throw new \RuntimeException('No such household.');
        $payer = self::person($payerId);

        return static function () use ($households, $household, $payer): string {
            $answer = $households->changePayer($household, $payer);

            return $answer instanceof Refusal ? $answer->code->value : 'changed';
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
