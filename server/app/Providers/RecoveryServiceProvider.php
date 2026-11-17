<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Includes\RecordInclude;
use App\Contracts\PathRecordResolver;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\Queues\QueueReader;
use App\Contracts\Queues\QueueSummary;
use App\Contracts\Recovery\RecoveryCases;
use App\Enums\Catalogue\QueueKey;
use App\Enums\Payments\PaymentsChargeOrigin;
use App\Enums\Recovery\RecoveryCaseInclude;
use App\Enums\SignIn\SinglePurposeLinkSubject;
use App\Enums\SignIn\SinglePurposeLinkType;
use App\Jobs\Recovery\AnnounceRecoveryMoments;
use App\Jobs\Recovery\RetryFailedCharges;
use App\Models\Payments\Charge;
use App\Models\Payments\PaymentMethod;
use App\Models\Recovery\RecoveryCase;
use App\Services\Includes\RecordIncludes;
use App\Services\Recovery\MethodRequestPathResolver;
use App\Services\Recovery\MethodRequests;
use App\Services\Recovery\MethodSavedNotices;
use App\Services\Recovery\PaymentsToRecover;
use App\Services\Recovery\RecoveryCaseMessagesInclude;
use App\Services\Recovery\RecoveryCaseNotesInclude;
use App\Services\Recovery\RecoveryCasePathResolver;
use App\Services\Recovery\RecoveryCaseService;
use App\Services\Recovery\RecoveryDailySummary;
use App\Services\Recovery\RecoveryNotices;
use App\Services\Recovery\RecoveryReader;
use App\Services\Recovery\RecoveryReferenceHolder;
use App\Services\Recovery\RecoveryRetries;
use App\Support\Api\PathRecords;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationSequences;
use App\Support\Payments\ChargeFollowUps;
use App\Support\Payments\SavedMethodFollowUps;
use App\Support\People\PersonReferenceHolders;
use App\Support\Permissions\RecordsUnderSubjects;
use App\Support\Queues\QueueDeclaration;
use App\Support\Queues\QueueDeclarations;
use App\Support\Recovery\RecoverySettings;
use App\Support\Scheduling\SchedulableJobs;
use App\Support\Seams\SinglePurposeLinkTypes;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use App\Support\SignIn\LinkSubject;
use App\Support\SignIn\LinkSubjects;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\ServiceProvider;

/**
 * The recovery part (docs/design.md PAY-9, PAY-21 to PAY-25, PAY-28 to PAY-30, PAY-34, PAY-49, MSG-2): the
 * cases of failed payments, their retries, holds and closings, their sequences of messages with the link
 * of each case, and the requests to save a method. The admins' work on cases is added to the part later.
 *
 * It fulfils the seam {@see RecoveryCases}, by which the follow-up of a failed charge opens a case. It
 * declares its settings, its notices and its sequences; resolves `recoveryCaseId`; owns the type of link
 * `payOverdue` and finds the case a link is for, whose invoices and charges are under it for the link's
 * token; registers what follows a retry's outcome and what follows a method saved, which retries every
 * open case of its payer at once; moves a merged person's references; and schedules the hourly retries
 * and the daily moments.
 */
final class RecoveryServiceProvider extends ServiceProvider
{
    /**
     * Bind the part's answer to the seam.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(RecoveryCases::class, RecoveryCaseService::class);
    }

    /**
     * Declare and register everything the part adds to the parts before it.
     */
    public function boot(): void
    {
        $settings = $this->app->make(SettingDeclarations::class);
        foreach (RecoverySettings::declarations() as $declaration) {
            $settings->declare($declaration);
        }
        $checks = $this->app->make(SettingChecks::class);
        $checks->add(RecoverySettings::RETRY_DAYS, RecoverySettings::retryDaysProblem(...));
        $checks->add(RecoverySettings::NEEDS_CONTACT_DAY, SettingChecks::between(1, RecoverySettings::LATEST_RETRY_DAY));
        $checks->add(RecoverySettings::FINAL_NOTICE_DAYS_BEFORE, SettingChecks::between(1, 14));

        $this->app->make(PathRecords::class)->register('recoveryCaseId', fn (): PathRecordResolver => $this->app->make(RecoveryCasePathResolver::class));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(RecoveryReferenceHolder::class));

        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach (RecoveryNotices::entries() as $entry) {
            $catalogue->declare($entry);
        }
        $catalogue->declare(RecoveryDailySummary::notification());
        $sequences = $this->app->make(NotificationSequences::class);
        foreach (RecoveryNotices::sequences() as $sequence) {
            $sequences->declare($sequence);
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
        // A request's link saves a method for the person it asks, while it still asks and they hold none
        // (D130, D227); its token reaches the request alone, and reads nothing.
        $this->app->make(LinkSubjects::class)->add(SinglePurposeLinkSubject::MethodRequest, function (string $requestId): ?LinkSubject {
            $requests = $this->app->make(MethodRequests::class);
            $request = $requests->find($requestId);

            return $request === null ? null : new LinkSubject($request, $requests->personOf($request));
        });
        $this->app->make(SinglePurposeLinkTypes::class)->own(SinglePurposeLinkType::SaveMethod, function (string $requestId): bool {
            $requests = $this->app->make(MethodRequests::class);
            $request = $requests->find($requestId);

            return $request !== null && $requests->linkStands($request);
        });
        // The queue of payments to recover (QUE-3, PAY-26, PAY-49) with its own daily summary (PAY-27), and the includes of a case's read (R577).
        $this->app->make(QueueDeclarations::class)->declare(new QueueDeclaration(QueueKey::PaymentsToRecover, 'Payments to recover', [QueueKey::PaymentsToRecover->startingRole()], fn (): QueueReader => $this->app->make(PaymentsToRecover::class), fn (): QueueSummary => $this->app->make(RecoveryDailySummary::class)));
        $includes = $this->app->make(RecordIncludes::class);
        $includes->add(RecoveryCaseInclude::Messages, fn (): RecordInclude => $this->app->make(RecoveryCaseMessagesInclude::class));
        $includes->add(RecoveryCaseInclude::Notes, fn (): RecordInclude => $this->app->make(RecoveryCaseNotesInclude::class));

        $this->app->make(PathRecords::class)->register('methodRequestId', fn (): PathRecordResolver => $this->app->make(MethodRequestPathResolver::class));
        $this->app->make(RecordsUnderSubjects::class)->add(RecoveryCase::class, fn (object $record, Model $case): bool => $case instanceof RecoveryCase && $this->app->make(RecoveryReader::class)->isUnder($record, $case));

        $this->app->make(ChargeFollowUps::class)->add(PaymentsChargeOrigin::RecoveryRetry, function (Charge $charge): void {
            $this->app->make(RecoveryRetries::class)->followUp($charge);
        });
        $this->app->make(SavedMethodFollowUps::class)->add('recovery', function (PaymentMethod $method): void {
            $this->app->make(RecoveryRetries::class)->onSavedMethod($method);
        });
        // A person who was asked is told once a method is saved, by whatever route (R568).
        $this->app->make(SavedMethodFollowUps::class)->add('recoveryMethodSaved', function (PaymentMethod $method): void {
            $this->app->make(MethodSavedNotices::class)->onSavedMethod($method);
        });

        $jobs = $this->app->make(SchedulableJobs::class);
        $jobs->register(RetryFailedCharges::class);
        $jobs->register(AnnounceRecoveryMoments::class);
        $this->callAfterResolving(Schedule::class, static function (Schedule $schedule): void {
            $schedule->job(RetryFailedCharges::class)->name(RetryFailedCharges::key())->hourly();
            $schedule->job(AnnounceRecoveryMoments::class)->name(AnnounceRecoveryMoments::key())->daily();
        });
    }
}
