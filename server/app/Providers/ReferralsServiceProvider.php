<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\PathRecordResolver;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\Referrals\JoinReferrals;
use App\Contracts\Referrals\PersonReferrals;
use App\Services\Referrals\JoinReferralService;
use App\Services\Referrals\PersonReferralService;
use App\Services\Referrals\ReferralPathResolver;
use App\Services\Referrals\ReferralReferenceHolder;
use App\Support\Api\PathRecords;
use App\Support\People\PersonReferenceHolders;
use App\Support\Referrals\ReferralSettings;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use Illuminate\Support\ServiceProvider;

/**
 * The referrals part (docs/design.md REF-1 to REF-4): members' referral codes, and a join that carries one
 * recorded as a referral of the member who holds it.
 *
 * It binds what joining records a referral through ({@see JoinReferrals}) and what a person's record reads
 * of their referrals ({@see PersonReferrals}), declares the settings of referrals with their checks, resolves
 * the path parameter `referralId`, and registers its references to people for a merge. Its operations are
 * in `routes/api/referrals.php`.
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
    }

    /**
     * Declare the settings and the path parameter, and register the references.
     */
    public function boot(): void
    {
        $settings = $this->app->make(SettingDeclarations::class);
        foreach (ReferralSettings::declarations() as $declaration) {
            $settings->declare($declaration);
        }
        foreach (ReferralSettings::checks() as $name => $check) {
            $this->app->make(SettingChecks::class)->add($name, $check);
        }
        $this->app->make(PathRecords::class)->register(ReferralPathResolver::PARAMETER, fn (): PathRecordResolver => $this->app->make(ReferralPathResolver::class));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(ReferralReferenceHolder::class));
    }
}
