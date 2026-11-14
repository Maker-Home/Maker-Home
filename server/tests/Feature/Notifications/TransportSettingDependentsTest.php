<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\ProviderState;
use App\Services\Integrations\ProviderAdministration;
use App\Support\Integrations\InstalledProvider;
use App\Support\Notifications\NotificationSettings;
use App\Support\Refusal;
use App\Support\Settings\SettingChecks;
use App\Support\System\SystemSettings;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;

/**
 * The transports that email and alerts go by still depend on being there (docs/design.md INT-13, INT-15,
 * LOG-5): the one a setting names is not switched off while the setting names it, nor the one transport in
 * use that carries email while no setting names one; and the alert's setting takes only an installed
 * transport that posts to a shared place.
 */
final class TransportSettingDependentsTest extends NotificationsTestCase
{
    public function test_the_transport_the_email_setting_names_is_not_switched_off_until_the_setting_changes(): void
    {
        $named = $this->transport(['carriesEmail']);
        $this->transport(['carriesEmail']);
        $this->settings->set(NotificationSettings::EMAIL_TRANSPORT, $named->id->value);

        $refused = $this->switchOff($named);
        $this->settings->set(NotificationSettings::EMAIL_TRANSPORT, '');
        $switched = $this->switchOff($this->provider($named->name()));

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::StillDependedOn, $refused->code);
        $this->assertStringContainsString(NotificationSettings::EMAIL_TRANSPORT, $refused->message);
        $this->assertInstanceOf(InstalledProvider::class, $switched);
        $this->assertSame(ProviderState::Off, $switched->state);
    }

    public function test_the_one_transport_in_use_that_carries_email_is_not_switched_off_while_no_setting_names_one(): void
    {
        $only = $this->transport(['carriesEmail']);
        $this->transport(['carriesChat']);
        $this->settings->set(NotificationSettings::EMAIL_TRANSPORT, '');

        $refused = $this->switchOff($only);
        $this->transport(['carriesEmail']);
        $switched = $this->switchOff($this->provider($only->name()));

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertStringContainsString('the only provider in use that carries email', $refused->message);
        $this->assertInstanceOf(InstalledProvider::class, $switched, 'With another in use that carries email, it may go.');
    }

    public function test_the_transport_alerts_are_posted_at_is_not_switched_off_until_the_setting_changes(): void
    {
        $this->transport(['carriesEmail']);
        $posting = $this->transport(['carriesChat', 'toSharedPlace']);
        $this->settings->set(SystemSettings::ALERT_TRANSPORT, $posting->id->value);

        $refused = $this->switchOff($posting);
        $this->settings->set(SystemSettings::ALERT_TRANSPORT, '');
        $switched = $this->switchOff($this->provider($posting->name()));

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertStringContainsString(SystemSettings::ALERT_TRANSPORT, $refused->message);
        $this->assertInstanceOf(InstalledProvider::class, $switched);
    }

    public function test_the_alert_setting_takes_an_installed_transport_that_posts_to_a_shared_place_or_nothing(): void
    {
        $checks = $this->app->make(SettingChecks::class);
        $posting = $this->transport(['carriesChat', 'toSharedPlace']);
        $directOnly = $this->transport(['carriesChat']);

        $this->assertNull($checks->problem(SystemSettings::ALERT_TRANSPORT, ''));
        $this->assertNull($checks->problem(SystemSettings::ALERT_TRANSPORT, $posting->id->value));
        $this->assertNotNull($checks->problem(SystemSettings::ALERT_TRANSPORT, $directOnly->id->value), 'A transport that posts to no shared place.');
        $this->assertNotNull($checks->problem(SystemSettings::ALERT_TRANSPORT, $this->ids->next()->value), 'An id no transport has.');
    }

    /**
     * Switch a provider off as an admin would.
     *
     * @param  InstalledProvider  $provider  The provider.
     */
    private function switchOff(InstalledProvider $provider): InstalledProvider|Refusal
    {
        $administration = $this->app->make(ProviderAdministration::class);

        return $this->actors->actingAs(FakeActorContext::person(), static fn (): InstalledProvider|Refusal => DB::transaction(static fn (): InstalledProvider|Refusal => $administration->changeState($provider, ProviderState::Off)));
    }
}
