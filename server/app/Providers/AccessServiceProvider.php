<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Access\AccessCertifications;
use App\Contracts\Access\AccessDoors;
use App\Contracts\People\PersonReferenceHolder;
use App\Services\Access\AccessCertificationReader;
use App\Services\Access\AccessReferenceHolder;
use App\Services\Access\OutsideDoors;
use App\Support\People\PersonReferenceHolders;
use Illuminate\Support\ServiceProvider;

/**
 * The access part (docs/design.md ACC-1, ACC-2, ACC-8, ACC-13): the one decider, the access check and
 * its record, each made by the container as it is asked for, none keeping state. It gives the decider
 * which doors are outside doors and what it reads of certifications ({@see AccessCertificationReader}),
 * and registers its holder of references to people for a merge. The types of credential add their resolvers to the
 * registry from their own parts; this part adds none.
 */
final class AccessServiceProvider extends ServiceProvider
{
    /**
     * Bind which doors are outside doors, and what the decider reads of certifications.
     */
    #[\Override]
    public function register(): void
    {
        $this->app->singleton(AccessDoors::class, OutsideDoors::class);
        $this->app->singleton(AccessCertifications::class, AccessCertificationReader::class);
    }

    /**
     * Register the holder of references to people.
     */
    public function boot(): void
    {
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(AccessReferenceHolder::class));
    }
}
