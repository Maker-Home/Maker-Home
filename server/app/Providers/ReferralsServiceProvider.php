<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\PathRecordResolver;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\Referrals\JoinReferrals;
use App\Contracts\Referrals\PersonReferrals;
use App\Enums\SettingGroup;
use App\Jobs\Referrals\SettleReferrals;
use App\Models\Referrals\Referral;
use App\Models\Referrals\ReferralCode;
use App\Services\Audit\AuditRecordNames;
use App\Services\Referrals\JoinReferralService;
use App\Services\Referrals\PersonReferralService;
use App\Services\Referrals\ReferralCodes;
use App\Services\Referrals\ReferralNotices;
use App\Services\Referrals\ReferralPathResolver;
use App\Services\Referrals\ReferralReferenceHolder;
use App\Services\Referrals\ReferralResources;
use App\Services\Referrals\ReferralSettling;
use App\Services\Referrals\ReferralStatusService;
use App\Services\Scheduling\ScheduledJobEvents;
use App\Support\Api\PathRecords;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\People\PersonReferenceHolders;
use App\Support\Referrals\ReferralSettings;
use App\Support\Scheduling\SchedulableJobs;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

/**
 * The referrals part (docs/design.md REF-1 to REF-4): members' referral codes, and a join that carries one
 * recorded as a referral of the member who holds it.
 *
 * It binds what joining records a referral through ({@see JoinReferrals}) and what a person's record reads
 * of their referrals ({@see PersonReferrals}), declares the settings of referrals with their checks, resolves
 * the path parameter `referralId`, registers its references to people for a merge, declares the notice of a
 * referral's reward, and registers and schedules the daily job that settles referrals. Its operations are in
 * `routes/api/referrals.php`.
 */
final class ReferralsServiceProvider extends ServiceProvider
{
    /**
     * Bind the part's contracts.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(JoinReferrals::class, JoinReferralService::class);
        $this->app->singleton(PersonReferrals::class, PersonReferralService::class);
        $this->app->singleton(JoinReferralService::class);
        $this->app->singleton(PersonReferralService::class);
        $this->app->singleton(ReferralResources::class);
        $this->app->singleton(ReferralCodes::class);
        $this->app->singleton(ReferralNotices::class);
        $this->app->singleton(ReferralPathResolver::class);
        $this->app->singleton(ReferralReferenceHolder::class);
        $this->app->singleton(ReferralSettling::class);
        $this->app->singleton(ReferralStatusService::class);
    }

    /**
     * Declare the settings, the path parameter and the notice, register the references, and schedule the job.
     */
    public function boot(): void
    {
        $recordNames = $this->app->make(AuditRecordNames::class);
        // A referral is named by its two people, never its code.
        $recordNames->addNamedBy(Referral::class, $recordNames->joining(Referral::class, 'referrer_person_id', ' referred ', 'referred_person_id'));
        $recordNames->addThroughParent(ReferralCode::class);
        $settings = $this->app->make(SettingDeclarations::class);
        foreach (ReferralSettings::declarations() as $declaration) {
            $settings->declare($declaration, SettingGroup::Financials);
        }
        foreach (ReferralSettings::checks() as $name => $check) {
            $this->app->make(SettingChecks::class)->add($name, $check);
        }
        $this->app->make(PathRecords::class)->register(ReferralPathResolver::PARAMETER, fn (): PathRecordResolver => $this->app->make(ReferralPathResolver::class));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(ReferralReferenceHolder::class));
        $catalogue = $this->app->make(NotificationCatalogue::class);
        foreach (ReferralNotices::entries() as $entry) {
            $catalogue->declare($entry);
        }
        $this->app->make(SchedulableJobs::class)->register(SettleReferrals::class);
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $zone = $this->app->make(ScheduledJobEvents::class)->organizationTimeZone();
            $schedule->job(SettleReferrals::class)->name(SettleReferrals::key())->daily()->timezone($zone);
        });
    }
}
