<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Includes\RecordInclude;
use App\Contracts\People\PersonReferenceHolder;
use App\Enums\People\PersonInclude;
use App\Models\IdentityChecks\IdentityCheck;
use App\Services\Audit\AuditRecordNames;
use App\Services\IdentityChecks\IdentityCheckReferenceHolder;
use App\Services\IdentityChecks\IdentityChecks;
use App\Services\IdentityChecks\LegalNameAcceptance;
use App\Services\IdentityChecks\PersonIdentityChecksInclude;
use App\Services\Includes\RecordIncludes;
use App\Support\People\PersonReferenceHolders;
use Illuminate\Support\ServiceProvider;

/**
 * The identity checks part (docs/design.md MEM-18, MEM-14): the record that a person's identity document
 * was looked at in person, in onboarding or on the admin's page of a person.
 *
 * It adds the include `identityChecks` to a person's read, and registers its holder of references to
 * people, so a merge moves the checks that name a person.
 */
final class IdentityChecksServiceProvider extends ServiceProvider
{
    /**
     * Bind each of the part's stateless services once.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(IdentityCheckReferenceHolder::class);
        $this->app->singleton(IdentityChecks::class);
        $this->app->singleton(LegalNameAcceptance::class);
        $this->app->singleton(PersonIdentityChecksInclude::class);
    }

    /**
     * Add the include and the holder.
     */
    public function boot(): void
    {
        $recordNames = $this->app->make(AuditRecordNames::class);
        $recordNames->addThroughParent(IdentityCheck::class);
        $this->app->make(RecordIncludes::class)->add(PersonInclude::IdentityChecks, fn (): RecordInclude => $this->app->make(PersonIdentityChecksInclude::class));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(IdentityCheckReferenceHolder::class));
    }
}
