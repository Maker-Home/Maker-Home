<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Access\CredentialResolver;
use App\Contracts\Includes\RecordInclude;
use App\Contracts\PathRecordResolver;
use App\Contracts\People\PersonReferenceHolder;
use App\Enums\Access\AccessCredentialType;
use App\Enums\People\PersonInclude;
use App\Enums\SettingGroup;
use App\Models\Badges\BadgeEnrollment;
use App\Services\Access\CredentialResolvers;
use App\Services\Audit\AuditRecordNames;
use App\Services\Badges\BadgeEnrollmentPathResolver;
use App\Services\Badges\BadgeEnrollmentReferenceHolder;
use App\Services\Badges\BadgeEnrollments;
use App\Services\Badges\BadgeEnrollmentsInclude;
use App\Services\Badges\BadgeResolver;
use App\Services\Badges\NewPhoneNoticeColumn;
use App\Services\Includes\RecordIncludes;
use App\Support\Api\PathRecords;
use App\Support\Badges\BadgeSettings;
use App\Support\People\PersonReferenceHolders;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use Illuminate\Support\ServiceProvider;

/**
 * The badges part (docs/design.md ACC-5, ACC-26, ACC-28, POR-5, MEM-14): the phones enrolled for people's
 * badges, and the badge as a type of credential.
 *
 * It adds the badge to the types of credential, so the access check finds whose a scanned code is through
 * the registry and never names this part; resolves the path parameter `badgeEnrollmentId`; declares the
 * limit of enrollments; and registers its holder of references to people, so a merge revokes and moves a
 * person's enrollments.
 */
final class BadgesServiceProvider extends ServiceProvider
{
    /**
     * Keep one answer of whether a use of a badge keeps the notice of a new phone owed yet, for the process.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(NewPhoneNoticeColumn::class);
        $this->app->singleton(BadgeEnrollmentPathResolver::class);
        $this->app->singleton(BadgeEnrollmentReferenceHolder::class);
        $this->app->singleton(BadgeEnrollments::class);
        $this->app->singleton(BadgeEnrollmentsInclude::class);
        $this->app->singleton(BadgeResolver::class);
    }

    /**
     * Add the type of credential, the path parameter, the setting and the holder.
     */
    public function boot(): void
    {
        $recordNames = $this->app->make(AuditRecordNames::class);
        $recordNames->addThroughParent(BadgeEnrollment::class);
        $this->app->make(RecordIncludes::class)->add(PersonInclude::BadgeEnrollments, fn (): RecordInclude => $this->app->make(BadgeEnrollmentsInclude::class));
        $this->app->make(CredentialResolvers::class)->add(AccessCredentialType::Badge, fn (): CredentialResolver => $this->app->make(BadgeResolver::class));
        $this->app->make(PathRecords::class)->register('badgeEnrollmentId', fn (): PathRecordResolver => $this->app->make(BadgeEnrollmentPathResolver::class));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(BadgeEnrollmentReferenceHolder::class));
        $settings = $this->app->make(SettingDeclarations::class);
        foreach (BadgeSettings::declarations() as $declaration) {
            $settings->declare($declaration, SettingGroup::Access);
        }
        $checks = $this->app->make(SettingChecks::class);
        foreach (BadgeSettings::checks() as $name => $check) {
            $checks->add($name, $check);
        }
    }
}
