<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\People\PersonReferenceHolder;
use App\Services\Access\AccessReferenceHolder;
use App\Support\People\PersonReferenceHolders;
use Illuminate\Support\ServiceProvider;

/**
 * The access part (docs/design.md ACC-1, ACC-2, ACC-8, ACC-13): the one decider, the access check and
 * its record, each made by the container as it is asked for, none keeping state. It registers its
 * holder of references to people for a merge. The types of credential add their resolvers to the
 * registry from their own parts; this part adds none.
 */
final class AccessServiceProvider extends ServiceProvider
{
    /**
     * Register the holder of references to people.
     */
    public function boot(): void
    {
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(AccessReferenceHolder::class));
    }
}
