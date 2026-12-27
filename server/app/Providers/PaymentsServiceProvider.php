<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Includes\RecordInclude;
use App\Contracts\Ledger\ChargesUnderWay;
use App\Contracts\Ledger\PayableLines;
use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\PathRecordResolver;
use App\Contracts\PathRecordResource;
use App\Contracts\People\PersonReferenceHolder;
use App\Enums\Billing\AccountInclude;
use App\Enums\Integrations\Capability;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Payments\ChargeInclude;
use App\Enums\Payments\PaymentPluginUse;
use App\Enums\SettingGroup;
use App\Enums\SettingType;
use App\Jobs\Payments\SettlePendingCharges;
use App\Models\Payments\Charge;
use App\Models\Payments\ChargeLine;
use App\Models\Payments\MethodRemoval;
use App\Models\Payments\PaymentMethod;
use App\Services\Audit\AuditRecordNames;
use App\Services\Includes\RecordIncludes;
use App\Services\Integrations\PluginDependents;
use App\Services\Ledger\Ledger;
use App\Services\Payments\AccountPaymentMethodsInclude;
use App\Services\Payments\ChargeableLines;
use App\Services\Payments\ChargeHolds;
use App\Services\Payments\ChargeLinesInclude;
use App\Services\Payments\ChargeList;
use App\Services\Payments\ChargeMatters;
use App\Services\Payments\ChargePathResolver;
use App\Services\Payments\Charger;
use App\Services\Payments\ChargeRecordResource;
use App\Services\Payments\ChargeSettling;
use App\Services\Payments\ChargeWorker;
use App\Services\Payments\CreditFirstCharges;
use App\Services\Payments\MethodWorker;
use App\Services\Payments\PaymentMethodPathResolver;
use App\Services\Payments\PaymentMethods;
use App\Services\Payments\PaymentMethodTokens;
use App\Services\Payments\PaymentPluginUses;
use App\Services\Payments\PaymentsReader;
use App\Services\Payments\PaymentsReferenceHolder;
use App\Services\Payments\StuckAge;
use App\Support\Api\PathRecords;
use App\Support\Audit\PersonFieldRecords;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Ledger\LedgerAmounts;
use App\Support\Memberships\Money;
use App\Support\Payments\BilledElsewhere;
use App\Support\Payments\ChargeFollowUps;
use App\Support\Payments\PaymentsQueue;
use App\Support\Payments\PaymentsSettings;
use App\Support\Payments\SavedMethodFollowUps;
use App\Support\People\PersonReferenceHolders;
use App\Support\SettingDeclarations;
use App\Support\Settings\ReencryptableStores;
use App\Support\Settings\SettingChecks;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\ServiceProvider;

/**
 * The payments part (PAY-1, PAY-3, PAY-9, PAY-16, PAY-46 to PAY-48, INT-13, INT-15,
 * MIG-14): the saved methods, and the charger, the one place a payment plugin is told to charge, with
 * the worker that carries each charge out on the queue of calls to a payment company and the job that
 * settles what waits on a plugin every ten minutes.
 *
 * Who bills a line's thing elsewhere ({@see BilledElsewhere}), what follows a charge's outcome by its
 * origin ({@see ChargeFollowUps}) and what follows a method becoming the saved one
 * ({@see SavedMethodFollowUps}) are registries other parts add to; this part adds memberships to the
 * first. The matrix of what each payment plugin is used for is a setting with its check. A plugin the
 * matrix gives a yes, one of a payment company that keeps a saved method, and one with work unsettled
 * are not switched off. The tokens are a re-encryptable store, and a merge moves a person's methods and
 * charges to the person kept.
 */
final class PaymentsServiceProvider extends ServiceProvider
{
    /**
     * Bind the part's services and registries.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(BilledElsewhere::class);
        $this->app->singleton(ChargeFollowUps::class);
        $this->app->singleton(SavedMethodFollowUps::class);
        $this->app->singleton(PaymentsQueue::class, static fn (): PaymentsQueue => new PaymentsQueue);
        $this->app->singleton(PaymentMethods::class);
        $this->app->singleton(Charger::class);
        $this->app->singleton(ChargesUnderWay::class, ChargeHolds::class);
        $this->app->singleton(PayableLines::class, ChargeableLines::class);
        // The ledger's writer asks which lines may be paid, whose decider reads standings that reach the
        // writer again: it is given a proxy made at its first use, which breaks the loop.
        $this->app->when(Ledger::class)->needs(PayableLines::class)->give(static fn (Application $app): PayableLines => (new \ReflectionClass(ChargeableLines::class))
            ->newLazyProxy(static fn (): ChargeableLines => $app->make(ChargeableLines::class)));
        $this->app->singleton(ChargeWorker::class);
        $this->app->singleton(MethodWorker::class);
        $this->app->singleton(ChargeSettling::class);
        $this->app->singleton(PaymentsReader::class);
        $this->app->singleton(AccountPaymentMethodsInclude::class);
        $this->app->singleton(ChargeLinesInclude::class);
        $this->app->singleton(ChargeHolds::class);
        $this->app->singleton(ChargeList::class);
        $this->app->singleton(ChargeMatters::class);
        $this->app->singleton(ChargePathResolver::class);
        $this->app->singleton(ChargeableLines::class);
        $this->app->singleton(CreditFirstCharges::class);
        $this->app->singleton(PaymentMethodPathResolver::class);
        $this->app->singleton(PaymentMethodTokens::class);
        $this->app->singleton(PaymentPluginUses::class);
        $this->app->singleton(PaymentsReferenceHolder::class);
        $this->app->singleton(StuckAge::class);
    }

    /**
     * Declare the settings with their checks, and join the registries the part takes part in.
     */
    public function boot(): void
    {
        $recordNames = $this->app->make(AuditRecordNames::class);
        // A charge is named by its amount and its person, and a saved method by its type and its person, never its card's details.
        $recordNames->addNamedBy(Charge::class, $recordNames->withReference(Charge::class, static fn (Charge $charge): string => LedgerAmounts::words(new Money($charge->amount, $charge->currency)), ' for ', 'person_id'));
        $recordNames->addNamedBy(PaymentMethod::class, $recordNames->withReference(PaymentMethod::class, static fn (PaymentMethod $method): string => ucfirst($method->type->value), ' of ', 'person_id'));
        $recordNames->addThroughParent(ChargeLine::class, MethodRemoval::class);
        $this->app->make(RecordIncludes::class)->add(AccountInclude::PaymentMethods, fn (): RecordInclude => $this->app->make(AccountPaymentMethodsInclude::class));
        $this->app->make(RecordIncludes::class)->add(ChargeInclude::Lines, fn (): RecordInclude => $this->app->make(ChargeLinesInclude::class));
        $settings = $this->app->make(SettingDeclarations::class);
        $checks = $this->app->make(SettingChecks::class);
        foreach (PaymentsSettings::declarations() as $declaration) {
            $settings->declare($declaration, SettingGroup::Financials);
            if ($declaration->type === SettingType::Integer) {
                $checks->add($declaration->name, SettingChecks::atLeast(1));
            }
        }
        // The matrix gives a yes only to a payment plugin that can take it, and its writers take the lock of
        // the plugins' states first, so a yes and a plugin switched off never pass at one moment (PAY-4, INT-15).
        $checks->add(PaymentsSettings::PLUGIN_USES, fn (string|int|bool|array $value): ?string => $this->app->make(PaymentPluginUses::class)->problem($value));
        $dependents = $this->app->make(PluginDependents::class);
        $dependents->choosingSetting(PaymentsSettings::PLUGIN_USES, fn (string|int|bool|array $value): ?string => $this->app->make(PaymentPluginUses::class)->problem($value));
        // A plugin the matrix gives a yes is not switched off under it (INT-15).
        $dependents->add(function (InstalledPlugin $plugin): ?string {
            if ($plugin->manifest->capability !== Capability::PaymentInterface) {
                return null;
            }
            $uses = $this->app->make(PaymentPluginUses::class)->storedUsesOf($plugin);

            return array_any($uses, static fn (PaymentPluginUse $use): bool => $use->isCustomers()) ? 'It is offered at checkout; remove it in Payment settings first.' : null;
        });
        $dependents->add(function (InstalledPlugin $plugin): ?string {
            if ($plugin->manifest->capability !== Capability::PaymentInterface) {
                return null;
            }

            return in_array(PaymentPluginUse::AdminCharges, $this->app->make(PaymentPluginUses::class)->storedUsesOf($plugin), true) ? 'An admin may charge to it; set that to No in Payment settings first.' : null;
        });

        $paths = $this->app->make(PathRecords::class);
        $paths->register('chargeId', fn (): PathRecordResolver => $this->app->make(ChargePathResolver::class));
        $paths->registerResource(ChargeRecordResource::PARAMETER, fn (): PathRecordResource => $this->app->make(ChargeRecordResource::class));
        $paths->register('paymentMethodId', fn (): PathRecordResolver => $this->app->make(PaymentMethodPathResolver::class));

        $this->app->make(PersonFieldRecords::class)->add(PaymentMethod::class);

        // A plugin of a payment company that keeps a saved method, or one that has a charge, a removal or a
        // hand-over unsettled, is not switched off under it (INT-15).
        $this->app->make(PluginDependents::class)->add(function (InstalledPlugin $plugin): ?string {
            if ($plugin->manifest->capability !== Capability::PaymentInterface) {
                return null;
            }
            $kept = $this->app->make(PaymentMethods::class)->keptAt($plugin);

            return $kept === 0 ? null : "It keeps {$kept} saved payment methods; those members save one at another company first.";
        });
        $this->app->make(PluginDependents::class)->add(function (InstalledPlugin $plugin): ?string {
            if ($plugin->manifest->capability !== Capability::PaymentInterface) {
                return null;
            }
            $methods = $this->app->make(PaymentMethods::class);
            $counts = array_filter([
                'charges' => $this->app->make(ChargeSettling::class)->chargesWaitingAt($plugin),
                'removals of a saved method' => $methods->removalsWaitingAt($plugin),
                'hand-overs' => $methods->handOversWaitingAt($plugin),
            ], static fn (int $count): bool => $count > 0);
            if ($counts === []) {
                return null;
            }
            $parts = array_map(static fn (string $what, int $count): string => "{$count} {$what}", array_keys($counts), array_values($counts));
            $last = array_pop($parts);
            $listed = $parts === [] ? $last : implode(', ', $parts).' and '.$last;

            return "It has {$listed} not yet settled; disable it once they are settled.";
        });

        // Added once every part has booted, so the settings' own store stays first in the list.
        $this->app->booted(function (): void {
            $this->app->make(ReencryptableStores::class)->add('paymentMethodTokens', fn (): PaymentMethodTokens => $this->app->make(PaymentMethodTokens::class));
        });

        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(PaymentsReferenceHolder::class));

        // A membership the import source bills is charged by it, and never here (MIG-14).
        $this->app->make(BilledElsewhere::class)->add(InvoiceLineType::MembershipTerm, function (string $membershipId): bool {
            return $this->app->make(MembershipRepository::class)->find($membershipId)?->isInChargeElsewhere() ?? false;
        });

        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->job(SettlePendingCharges::class)->everyTenMinutes();
        });
    }
}
