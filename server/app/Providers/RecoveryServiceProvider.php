<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Includes\RecordInclude;
use App\Contracts\PathRecordResolver;
use App\Contracts\PathRecordResource;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\Recovery\RecoveryCaseRepository;
use App\Contracts\Tasks\TaskListReader;
use App\Contracts\Tasks\TaskListSummary;
use App\Enums\Catalogue\TaskListKey;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Enums\Recovery\RecoveryCaseInclude;
use App\Enums\SettingGroup;
use App\Enums\SignIn\SinglePurposeLinkSubject;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Jobs\Recovery\AnnounceRecoveryMoments;
use App\Jobs\Recovery\RetryFailedCharges;
use App\Models\Payments\Charge;
use App\Models\Payments\PaymentMethod;
use App\Models\Recovery\RecoveryCase;
use App\Models\Recovery\RecoveryCaseLine;
use App\Models\Recovery\RecoveryCaseNote;
use App\Models\Recovery\RecoveryClosure;
use App\Models\Recovery\RecoveryHold;
use App\Services\Audit\AuditRecordNames;
use App\Services\Includes\RecordIncludes;
use App\Services\Recovery\PaymentsToRecover;
use App\Services\Recovery\RecoveryAnnouncements;
use App\Services\Recovery\RecoveryCaseChargesInclude;
use App\Services\Recovery\RecoveryCaseLinesInclude;
use App\Services\Recovery\RecoveryCaseListing;
use App\Services\Recovery\RecoveryCaseMessages;
use App\Services\Recovery\RecoveryCaseMessagesInclude;
use App\Services\Recovery\RecoveryCaseNotes;
use App\Services\Recovery\RecoveryCaseNotesInclude;
use App\Services\Recovery\RecoveryCasePathResolver;
use App\Services\Recovery\RecoveryCaseReceivers;
use App\Services\Recovery\RecoveryCaseRecordResource;
use App\Services\Recovery\RecoveryCaseResources;
use App\Services\Recovery\RecoveryCaseService;
use App\Services\Recovery\RecoveryCaseStillOpen;
use App\Services\Recovery\RecoveryClosures;
use App\Services\Recovery\RecoveryComeBackStillOpen;
use App\Services\Recovery\RecoveryDailySummary;
use App\Services\Recovery\RecoveryFollowUps;
use App\Services\Recovery\RecoveryHolds;
use App\Services\Recovery\RecoveryMoments;
use App\Services\Recovery\RecoveryNotices;
use App\Services\Recovery\RecoveryReader;
use App\Services\Recovery\RecoveryReferenceHolder;
use App\Services\Recovery\RecoveryReminders;
use App\Services\Recovery\RecoveryRetries;
use App\Services\Recovery\RecoveryTargets;
use App\Services\Recovery\Reports\RecoveryByStepReport;
use App\Services\Recovery\Reports\RecoveryCaseListReport;
use App\Services\Recovery\Reports\RecoveryReportCases;
use App\Services\Recovery\Reports\RecoveryResultsReport;
use App\Services\Scheduling\ScheduledJobEvents;
use App\Support\Api\PathRecords;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationSequences;
use App\Support\Payments\ChargeFollowUps;
use App\Support\Payments\SavedMethodFollowUps;
use App\Support\People\PersonReferenceHolders;
use App\Support\Permissions\RecordsUnderSubjects;
use App\Support\Recovery\RecoverySettings;
use App\Support\Scheduling\SchedulableJobs;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use App\Support\SignIn\LinkSubject;
use App\Support\SignIn\LinkSubjects;
use App\Support\Stubs\SinglePurposeLinkTypes;
use App\Support\Tasks\TaskListDeclaration;
use App\Support\Tasks\TaskListDeclarations;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\ServiceProvider;

/**
 * The recovery part (PAY-9, PAY-21 to PAY-25, PAY-28 to PAY-30, PAY-34, MSG-2): the cases of failed
 * payments, their retries, holds and closings, and their sequences of messages with the link of each
 * case.
 *
 * The follow-up of a failed charge opens a case through {@see RecoveryCaseRepository}. The type of link
 * `payOverdue` is this part's: it finds the case a link is for, whose invoices and charges are under it
 * for the link's token. A method saved retries every open case of its payer at once. Retries run hourly,
 * and the moments are announced daily.
 */
final class RecoveryServiceProvider extends ServiceProvider
{
    /**
     * Bind the part's services once, and its contract.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(RecoveryCaseRepository::class, RecoveryCaseService::class);
        $this->app->singleton(PaymentsToRecover::class);
        $this->app->singleton(RecoveryAnnouncements::class);
        $this->app->singleton(RecoveryByStepReport::class);
        $this->app->singleton(RecoveryCaseResources::class);
        $this->app->singleton(RecoveryCaseListReport::class);
        $this->app->singleton(RecoveryCaseChargesInclude::class);
        $this->app->singleton(RecoveryCaseLinesInclude::class);
        $this->app->singleton(RecoveryCaseListing::class);
        $this->app->singleton(RecoveryCaseMessages::class);
        $this->app->singleton(RecoveryCaseMessagesInclude::class);
        $this->app->singleton(RecoveryCaseNotes::class);
        $this->app->singleton(RecoveryCaseNotesInclude::class);
        $this->app->singleton(RecoveryCasePathResolver::class);
        $this->app->singleton(RecoveryCaseReceivers::class);
        $this->app->singleton(RecoveryCaseService::class);
        $this->app->singleton(RecoveryCaseStillOpen::class);
        $this->app->singleton(RecoveryClosures::class);
        $this->app->singleton(RecoveryComeBackStillOpen::class);
        $this->app->singleton(RecoveryDailySummary::class);
        $this->app->singleton(RecoveryFollowUps::class);
        $this->app->singleton(RecoveryHolds::class);
        $this->app->singleton(RecoveryMoments::class);
        $this->app->singleton(RecoveryReader::class);
        $this->app->singleton(RecoveryReferenceHolder::class);
        $this->app->singleton(RecoveryReminders::class);
        $this->app->singleton(RecoveryReportCases::class);
        $this->app->singleton(RecoveryResultsReport::class);
        $this->app->singleton(RecoveryRetries::class);
        $this->app->singleton(RecoveryTargets::class);
        $this->app->singleton(RecoveryCaseRecordResource::class);
    }

    /**
     * Declare the settings with their checks, and join the registries the part takes part in.
     */
    public function boot(): void
    {
        $recordNames = $this->app->make(AuditRecordNames::class);
        $recordNames->addNamedBy(RecoveryCase::class, $recordNames->byReference(RecoveryCase::class, 'payer_person_id'));
        $recordNames->addThroughParent(RecoveryCaseLine::class, RecoveryCaseNote::class, RecoveryClosure::class, RecoveryHold::class);
        $settings = $this->app->make(SettingDeclarations::class);
        foreach (RecoverySettings::declarations() as $declaration) {
            $settings->declare($declaration, SettingGroup::Financials);
        }
        $checks = $this->app->make(SettingChecks::class);
        $checks->add(RecoverySettings::RETRY_DAYS, RecoverySettings::retryDaysProblem(...));
        $checks->add(RecoverySettings::NEEDS_CONTACT_DAY, SettingChecks::between(1, RecoverySettings::LATEST_RETRY_DAY));
        $checks->add(RecoverySettings::FINAL_NOTICE_DAYS_BEFORE, SettingChecks::between(1, 14));

        $this->app->make(PathRecords::class)->register('recoveryCaseId', fn (): PathRecordResolver => $this->app->make(RecoveryCasePathResolver::class));
        $this->app->make(PathRecords::class)->registerResource(RecoveryCaseRecordResource::PARAMETER, fn (): PathRecordResource => $this->app->make(RecoveryCaseRecordResource::class));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(RecoveryReferenceHolder::class));

        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach (RecoveryNotices::entries() as $entry) {
            $catalogue->declare($entry);
        }
        $catalogue->declare(RecoveryDailySummary::notification());
        $sequences = $this->app->make(NotificationSequences::class);
        foreach (RecoveryNotices::sequences() as $sequence) {
            $sequences->declare($sequence, SettingGroup::Financials);
        }

        // A case's link pays what that case owes, while the case is open (SEC-32, PAY-24); its token sees
        // the case and its invoices, and nothing else of the payer.
        $this->app->make(LinkSubjects::class)->add(SinglePurposeLinkSubject::RecoveryCase, function (string $caseId): ?LinkSubject {
            $reader = $this->app->make(RecoveryReader::class);
            $case = $reader->find($caseId);

            return $case === null ? null : new LinkSubject($case, $reader->payerOf($case));
        });
        $this->app->make(SinglePurposeLinkTypes::class)->own(SinglePurposeLinkType::PayOverdue, function (string $caseId): bool {
            $reader = $this->app->make(RecoveryReader::class);
            $case = $reader->find($caseId);

            return $case !== null && $reader->standing($case)->isOpen();
        });
        // The task list of payments to recover (QUE-3, PAY-26) with its own daily summary (PAY-27), and the includes of a case's read (API-25).
        $this->app->make(TaskListDeclarations::class)->declare(new TaskListDeclaration(TaskListKey::PaymentsToRecover, 'Payments to recover', [TaskListKey::PaymentsToRecover->startingRole()], fn (): TaskListReader => $this->app->make(PaymentsToRecover::class), fn (): TaskListSummary => $this->app->make(RecoveryDailySummary::class)));
        $includes = $this->app->make(RecordIncludes::class);
        $includes->add(RecoveryCaseInclude::Messages, fn (): RecordInclude => $this->app->make(RecoveryCaseMessagesInclude::class));
        $includes->add(RecoveryCaseInclude::Notes, fn (): RecordInclude => $this->app->make(RecoveryCaseNotesInclude::class));
        $includes->add(RecoveryCaseInclude::Lines, fn (): RecordInclude => $this->app->make(RecoveryCaseLinesInclude::class));
        $includes->add(RecoveryCaseInclude::Charges, fn (): RecordInclude => $this->app->make(RecoveryCaseChargesInclude::class));

        $this->app->make(RecordsUnderSubjects::class)->add(RecoveryCase::class, fn (object $record, Model $case): bool => $case instanceof RecoveryCase && $this->app->make(RecoveryReader::class)->isUnder($record, $case));

        $this->app->make(ChargeFollowUps::class)->add(PaymentsChargeOrigin::RecoveryRetry, function (Charge $charge): void {
            $this->app->make(RecoveryRetries::class)->followUp($charge);
        });
        $this->app->make(SavedMethodFollowUps::class)->add('recovery', function (PaymentMethod $method): void {
            $this->app->make(RecoveryRetries::class)->onSavedMethod($method);
        });

        $jobs = $this->app->make(SchedulableJobs::class);
        $jobs->register(RetryFailedCharges::class);
        $jobs->register(AnnounceRecoveryMoments::class);
        // The moments are announced at noon in the organization's own time zone, inside the decent hours
        // of texts, so a final notice that goes by text goes with them (NTF-7).
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->job(RetryFailedCharges::class)->name(RetryFailedCharges::key())->hourly();
            $schedule->job(AnnounceRecoveryMoments::class)->name(AnnounceRecoveryMoments::key())->dailyAt('12:00')
                ->timezone($this->app->make(ScheduledJobEvents::class)->organizationTimeZone());
        });
    }
}
