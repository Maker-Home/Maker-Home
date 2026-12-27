<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Billing\RenewalHold;
use App\Contracts\Includes\RecordInclude;
use App\Contracts\Ledger\PaidLineHandler;
use App\Contracts\Memberships\RefundedMembershipTerms;
use App\Contracts\People\PersonReferenceHolder;
use App\Enums\Billing\AccountInclude;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\RenewalHoldReason;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Enums\SettingGroup;
use App\Jobs\Billing\AnnounceComingCharges;
use App\Jobs\Billing\ChargeDueAccounts;
use App\Jobs\Billing\OpenUnpaidInvoiceCases;
use App\Jobs\Billing\VoidEndedTerms;
use App\Models\Billing\AccountBillingDay;
use App\Models\Billing\InvoiceRenewal;
use App\Models\Billing\RenewalResumption;
use App\Models\Payments\Charge;
use App\Services\Audit\AuditRecordNames;
use App\Services\Billing\AccountBilledThingsInclude;
use App\Services\Billing\BillingAccounts;
use App\Services\Billing\BillingDays;
use App\Services\Billing\BillingNotices;
use App\Services\Billing\BillingRunRows;
use App\Services\Billing\BillingSchedule;
use App\Services\Billing\ChargeableMethods;
use App\Services\Billing\ComingCharges;
use App\Services\Billing\DueAccounts;
use App\Services\Billing\EndedTerms;
use App\Services\Billing\EndedTermVoids;
use App\Services\Billing\FirstTermInvoices;
use App\Services\Billing\MembershipDueItems;
use App\Services\Billing\MembershipTermPaid;
use App\Services\Billing\RefundedMembershipTermReader;
use App\Services\Billing\RenewalCases;
use App\Services\Billing\RenewalResumptions;
use App\Services\Billing\RenewalsByInvoice;
use App\Services\Billing\ReversedTermHold;
use App\Services\Billing\UnpaidRenewalInvoices;
use App\Services\Includes\RecordIncludes;
use App\Services\Ledger\PaidLineHandlers;
use App\Services\Scheduling\ScheduledJobEvents;
use App\Support\Billing\BillingSettings;
use App\Support\Billing\CardExpiringReason;
use App\Support\Billing\NoSavedMethodReason;
use App\Support\Billing\RenewalComingReason;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Payments\ChargeFollowUps;
use App\Support\People\PersonReferenceHolders;
use App\Support\Scheduling\SchedulableJobs;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use App\Support\Stubs\DueItemSources;
use App\Support\Stubs\RenewalHolds;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * The billing part (PAY-6 to PAY-8, PAY-13, PAY-20, PAY-22, PAY-29, PAY-32, PAY-33, PAY-38,
 * PAY-43, MIG-27): each account's billing day, read and written by {@see BillingDays} alone, and the
 * billing schedule, the one decider of what is due and when ({@see BillingSchedule}). The arithmetic
 * every billing package reads, a billing day's rule, a term and proration, is pure and under
 * `App\Support\Billing`, so it needs no binding.
 *
 * The terms whose payment went back are what standing asks ({@see RefundedMembershipTerms}). The handler
 * of a membership's term paid in full is the one writer of its paid span. The follow-up of a renewal's
 * charge opens a case for each thing on a charge that failed. Each account due is billed hourly, terms
 * ended unpaid are voided hourly, what is coming is told daily, and a case is opened daily for each
 * renewal by invoice not paid after its due day (PAY-22), the daily jobs in the organization's time zone.
 * A merge moves a person's billing days and run rows to the person kept (MEM-14).
 */
final class BillingServiceProvider extends ServiceProvider
{
    /**
     * Bind the part's services.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(BillingDays::class);
        $this->app->singleton(RefundedMembershipTerms::class, RefundedMembershipTermReader::class);
        $this->app->singleton(AccountBilledThingsInclude::class);
        $this->app->singleton(BillingAccounts::class);
        $this->app->singleton(BillingNotices::class);
        $this->app->singleton(BillingRunRows::class);
        $this->app->singleton(BillingSchedule::class);
        $this->app->singleton(CardExpiringReason::class);
        $this->app->singleton(ChargeableMethods::class);
        $this->app->singleton(ComingCharges::class);
        $this->app->singleton(DueAccounts::class);
        $this->app->singleton(EndedTermVoids::class);
        $this->app->singleton(EndedTerms::class);
        $this->app->singleton(FirstTermInvoices::class);
        $this->app->singleton(RefundedMembershipTermReader::class);
        $this->app->singleton(MembershipDueItems::class);
        $this->app->singleton(MembershipTermPaid::class);
        $this->app->singleton(NoSavedMethodReason::class);
        $this->app->singleton(RenewalCases::class);
        $this->app->singleton(RenewalComingReason::class);
        $this->app->singleton(RenewalResumptions::class);
        $this->app->singleton(RenewalsByInvoice::class);
        $this->app->singleton(UnpaidRenewalInvoices::class);
    }

    /**
     * Declare the settings with their checks, and join the registries the part takes part in.
     */
    public function boot(): void
    {
        $recordNames = $this->app->make(AuditRecordNames::class);
        $recordNames->addNamedBy(AccountBillingDay::class, $recordNames->byReference(AccountBillingDay::class, 'person_id', 'household_id'));
        $recordNames->addThroughParent(InvoiceRenewal::class, RenewalResumption::class);
        // The things billed to a payer, an include of the read of their account (API-25).
        $this->app->make(RecordIncludes::class)->add(AccountInclude::Things, fn (): RecordInclude => $this->app->make(AccountBilledThingsInclude::class));
        $people = $this->app->make(PersonReferenceHolders::class);
        $people->register(fn (): PersonReferenceHolder => $this->app->make(BillingDays::class));
        $people->register(fn (): PersonReferenceHolder => $this->app->make(BillingRunRows::class));
        $people->register(fn (): PersonReferenceHolder => $this->app->make(RenewalResumptions::class));

        $holds = $this->app->make(RenewalHolds::class);
        foreach ([RenewalHoldReason::TermRefunded, RenewalHoldReason::TermVoided] as $reason) {
            $holds->add($reason, fn (): RenewalHold => $this->app->make(ReversedTermHold::class, ['holdsFor' => $reason]));
        }

        $settings = $this->app->make(SettingDeclarations::class);
        $checks = $this->app->make(SettingChecks::class);
        foreach (BillingSettings::declarations() as $declaration) {
            $settings->declare($declaration, SettingGroup::Financials);
            $checks->add($declaration->name, $declaration->name === BillingSettings::CHARGE_FROM_HOUR ? SettingChecks::between(0, 23) : SettingChecks::atLeast(1));
        }

        $this->app->make(DueItemSources::class)->add('memberships', [InvoiceLineType::MembershipTerm], fn (): MembershipDueItems => $this->app->make(MembershipDueItems::class));
        $this->app->make(PaidLineHandlers::class)->register(InvoiceLineType::MembershipTerm, fn (): PaidLineHandler => $this->app->make(MembershipTermPaid::class));
        $this->app->make(ChargeFollowUps::class)->add(PaymentsChargeOrigin::Renewal, function (Charge $charge): void {
            $this->app->make(RenewalCases::class)->told($charge);
        });

        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach (BillingNotices::entries() as $entry) {
            $catalogue->declare($entry);
        }

        $jobs = $this->app->make(SchedulableJobs::class);
        $jobs->register(ChargeDueAccounts::class);
        $jobs->register(AnnounceComingCharges::class);
        $jobs->register(VoidEndedTerms::class);
        $jobs->register(OpenUnpaidInvoiceCases::class);
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->job(ChargeDueAccounts::class)->name(ChargeDueAccounts::key())->hourly();
            $schedule->job(VoidEndedTerms::class)->name(VoidEndedTerms::key())->hourly();
            $schedule->job(AnnounceComingCharges::class)->name(AnnounceComingCharges::key())->daily()
                ->timezone($this->app->make(ScheduledJobEvents::class)->organizationTimeZone());
            $schedule->job(OpenUnpaidInvoiceCases::class)->name(OpenUnpaidInvoiceCases::key())->daily()
                ->timezone($this->app->make(ScheduledJobEvents::class)->organizationTimeZone());
        });
    }
}
