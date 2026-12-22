<?php

declare(strict_types=1);

namespace App\Providers;

use App\Contracts\People\PersonReferenceHolder;
use App\Enums\SettingGroup;
use App\Services\Notifications\PhoneConfirmationReferenceHolder;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\PhoneConfirmationNotice;
use App\Support\Notifications\PhoneConfirmationSettings;
use App\Support\People\PersonReferenceHolders;
use App\Support\SettingDeclarations;
use App\Support\Settings\SettingChecks;
use Illuminate\Support\ServiceProvider;

/**
 * Confirming a phone number by a texted code, in the notifications part (docs/design.md SEC-14, MSG-9):
 * the settings of a code's life and of the limits on asking, with their checks; the text that carries the code, in
 * the catalogue of notifications; and the removal of a merged person's code. Nothing is bound: every class
 * of it is made as it is asked for.
 */
final class PhoneConfirmationsServiceProvider extends ServiceProvider
{
    /**
     * Declare the settings, their checks and the notice, and register the holder of references.
     */
    public function boot(): void
    {
        $settings = $this->app->make(SettingDeclarations::class);
        foreach (PhoneConfirmationSettings::declarations() as $declaration) {
            $settings->declare($declaration, SettingGroup::Communications);
        }
        $checks = $this->app->make(SettingChecks::class);
        $checks->add(PhoneConfirmationSettings::LIFETIME_SECONDS, SettingChecks::between(60, PhoneConfirmationSettings::MOST_LIFETIME_SECONDS));
        foreach ([
            PhoneConfirmationSettings::PER_PERSON_PER_HOUR,
            PhoneConfirmationSettings::PER_PERSON_PER_DAY,
            PhoneConfirmationSettings::PER_NUMBER_PER_HOUR,
            PhoneConfirmationSettings::PER_NUMBER_PER_DAY,
            PhoneConfirmationSettings::PER_ADDRESS_PER_HOUR,
        ] as $limit) {
            $checks->add($limit, SettingChecks::atLeast(1));
        }

        $this->app->make(NotificationCatalogue::class)->declare(PhoneConfirmationNotice::entry());
        $this->app->make(PersonReferenceHolders::class)->register(fn (): PersonReferenceHolder => $this->app->make(PhoneConfirmationReferenceHolder::class));
    }
}
