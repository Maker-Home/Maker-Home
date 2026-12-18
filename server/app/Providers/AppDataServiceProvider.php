<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Includes\RecordInclude;
use App\Contracts\People\PersonReferenceHolder;
use App\Enums\SignIn\CurrentTokenInclude;
use App\Models\AppData\AppData;
use App\Services\AppData\AppDataInclude;
use App\Services\AppData\AppDataReferenceHolder;
use App\Services\AppData\AppDataService;
use App\Services\Audit\AuditRecordNames;
use App\Services\Includes\RecordIncludes;
use App\Support\AppData\AppDataCaller;
use App\Support\People\PersonReferenceHolders;
use Illuminate\Support\ServiceProvider;

/**
 * The app data part (docs/design.md API-27): what an app keeps about a person, one JSON object for one
 * app and one person, read and written through {@see AppDataService} alone. It registers its holder of
 * references to people for a merge. Removing an app removes what it kept, in the sign-in part's removal
 * of the client.
 */
final class AppDataServiceProvider extends ServiceProvider
{
    /**
     * Bind the part's service.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(AppDataService::class);
        $this->app->singleton(AppDataCaller::class);
        $this->app->singleton(AppDataInclude::class);
        $this->app->singleton(AppDataReferenceHolder::class);
    }

    /**
     * Register the holder of references to people.
     */
    public function boot(): void
    {
        $recordNames = $this->app->make(AuditRecordNames::class);
        $recordNames->addThroughParent(AppData::class);
        $this->app->make(RecordIncludes::class)->add(CurrentTokenInclude::AppData, fn (): RecordInclude => $this->app->make(AppDataInclude::class));
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(AppDataReferenceHolder::class));
    }
}
