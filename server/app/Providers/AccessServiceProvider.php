<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Access\AccessAgeLines;
use App\Contracts\Access\AccessCertifications;
use App\Contracts\Access\AccessDoors;
use App\Contracts\Activity\ActivitySource;
use App\Contracts\People\PersonReferenceHolder;
use App\Contracts\PermissionAnswer;
use App\Enums\Activity\ActivityType;
use App\Services\Access\AccessCertificationReader;
use App\Services\Access\AccessRecords;
use App\Services\Access\AccessReferenceHolder;
use App\Services\Access\AgeLineTables;
use App\Services\Access\OutsideDoors;
use App\Services\Access\PlaceAgeLines;
use App\Services\Access\ScanActivitySource;
use App\Services\Activity\ActivitySources;
use App\Support\Api\Caller;
use App\Support\People\PersonReferenceHolders;
use Illuminate\Http\Request;
use Illuminate\Support\ServiceProvider;

/**
 * The access part (docs/design.md ACC-1, ACC-2, ACC-8, ACC-13): the one decider, the access check and
 * its record, each made by the container as it is asked for, none keeping state. It gives the decider
 * which doors are outside doors, what it reads of certifications ({@see AccessCertificationReader}) and
 * of age lines ({@see PlaceAgeLines}), registers its holder of references to people for a merge, and
 * gives the scan lines of a person's activity. The types of credential add their resolvers to the
 * registry from their own parts; this part adds none.
 */
final class AccessServiceProvider extends ServiceProvider
{
    /**
     * Bind which doors are outside doors, what the decider reads of certifications and of age lines, and
     * the one answer of whether the age lines' tables are there yet.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(AccessDoors::class, OutsideDoors::class);
        $this->app->singleton(AccessCertifications::class, AccessCertificationReader::class);
        $this->app->bind(AccessAgeLines::class, PlaceAgeLines::class);
        $this->app->singleton(AgeLineTables::class);
    }

    /**
     * Register the holder of references to people, and add the activity source of the scans, which asks
     * the caller of the request it is asked in.
     */
    public function boot(): void
    {
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(AccessReferenceHolder::class));
        $this->app->make(ActivitySources::class)->add(ActivityType::Scan, fn (): ActivitySource => new ScanActivitySource(
            $this->app->make(AccessRecords::class),
            $this->app->make(PermissionAnswer::class),
            fn (): Caller => Caller::of($this->app->make(Request::class)),
        ));
    }
}
