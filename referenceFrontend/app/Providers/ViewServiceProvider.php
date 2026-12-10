<?php

declare(strict_types=1);

namespace App\Providers;

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\ServiceProvider;

/**
 * Where the views find their components: the kit's are Blade's own folder, resources/views/components,
 * written `<x-button>`; a feature's own parts are resources/views/features/<feature>/, written
 * `<x-feature::billing.pay-with>` (docs/codingStandards.md, Pages, the kit and the features' parts).
 */
final class ViewServiceProvider extends ServiceProvider
{
    /**
     * Register the features' folder as the anonymous components of the prefix `feature`.
     */
    public function boot(): void
    {
        Blade::anonymousComponentPath(resource_path('views/features'), 'feature');
    }
}
