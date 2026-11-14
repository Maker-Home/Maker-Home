<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Contracts\Notifications\ChatAccounts;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\ProviderState;
use App\Services\Integrations\ProviderAdministration;
use App\Support\Integrations\InstalledProvider;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;

/**
 * A chat transport people's accounts are tied to still depends on being there (docs/design.md INT-15,
 * SLK-2): it is not switched off until they are untied.
 */
final class ChatTransportDependentsTest extends NotificationsTestCase
{
    public function test_a_chat_transport_with_accounts_tied_to_it_is_not_switched_off_until_they_are_untied(): void
    {
        $chat = $this->transport(['carriesChat']);
        $person = $this->people->person();
        $this->tieChat($person, $chat);

        $refused = $this->switchOff($chat);
        $this->assertTrue(DB::transaction(fn (): bool => $this->app->make(ChatAccounts::class)->untie($person, $chat)));
        $switched = $this->switchOff($this->provider($chat->name()));

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::StillDependedOn, $refused->code);
        $this->assertStringContainsString("1 people's chat accounts are tied to it", $refused->message);
        $this->assertInstanceOf(InstalledProvider::class, $switched);
        $this->assertSame(ProviderState::Off, $switched->state);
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
