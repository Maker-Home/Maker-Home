<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\Includes\RecordInclude;
use App\Contracts\People\PersonReferenceHolder;
use App\Enums\People\PersonInclude;
use App\Services\IdentityChecks\IdentityCheckReferenceHolder;
use App\Services\IdentityChecks\PersonIdentityChecksInclude;
use App\Services\Includes\RecordIncludes;
use App\Support\IdentityChecks\IdentityCheckSettings;
use App\Support\People\PersonReferenceHolders;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use Illuminate\Support\ServiceProvider;

/**
 * The identity checks part (docs/design.md MEM-18, SEC-35, MEM-14): the record that a person's identity
 * document was looked at in person, at orientation, and the setting of what is kept of it.
 *
 * It adds the include `identityChecks` to a person's read, declares the setting with its check, and
 * registers its holder of references to people, so a merge moves the checks that name a person.
 */
final class IdentityChecksServiceProvider extends ServiceProvider
{
    /**
     * Add the include, the setting and the holder.
     */
    public function boot(): void
    {
        $this->app->make(RecordIncludes::class)->add(PersonInclude::IdentityChecks, fn (): RecordInclude => $this->app->make(PersonIdentityChecksInclude::class));
        $settings = $this->app->make(SettingDeclarations::class);
        foreach (IdentityCheckSettings::declarations() as $declaration) {
            $settings->declare($declaration);
        }
        $checks = $this->app->make(SettingChecks::class);
        foreach (IdentityCheckSettings::checks() as $name => $check) {
            $checks->add($name, $check);
        }
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(IdentityCheckReferenceHolder::class));
    }
}
