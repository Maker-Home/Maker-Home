<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Contracts\Notifications\ChatAccounts;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PluginState;
use App\Enums\Notifications\LinkedBy;
use App\Services\Integrations\PluginAdministration;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;

/**
 * A chat transport people's accounts are tied to (docs/design.md INT-15, SLK-2): it is switched off while
 * they are tied, the ties stay, and they work again once it is on; one that was on and is now off takes
 * no new tie.
 */
final class ChatTransportDependentsTest extends NotificationsTestCase
{
    public function test_a_chat_transport_with_accounts_tied_to_it_is_switched_off_and_its_ties_stay_for_when_it_is_on_again(): void
    {
        $chat = $this->transport(['carriesChat']);
        $person = $this->people->person();
        $this->tieChat($person, $chat);

        $switched = $this->changeState($chat, PluginState::Off);
        $whileOff = $this->app->make(ChatAccounts::class)->getAccounts($person);
        $again = $this->changeState($this->plugin($chat->name()), PluginState::InUse);

        $this->assertInstanceOf(InstalledPlugin::class, $switched);
        $this->assertSame(PluginState::Off, $switched->state);
        $this->assertCount(1, $whileOff, 'The tie stays while the transport is off.');
        $this->assertInstanceOf(InstalledPlugin::class, $again);
        $this->assertCount(1, $this->app->make(ChatAccounts::class)->getAccounts($person), 'The tie works again once it is on.');
    }

    public function test_a_chat_transport_that_was_on_and_is_now_off_takes_no_new_account(): void
    {
        $chat = $this->transport(['carriesChat']);
        $this->assertInstanceOf(InstalledPlugin::class, $this->changeState($chat, PluginState::Off));
        $person = $this->people->person();

        $refused = DB::transaction(fn (): mixed => $this->app->make(ChatAccounts::class)->link($person, $this->plugin($chat->name()), 'U'.strtoupper(bin2hex(random_bytes(5))), LinkedBy::Hand));

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::ChatTransportOff, $refused->code);
        $this->assertSame([], $this->app->make(ChatAccounts::class)->getAccounts($person));
    }

    /**
     * Give a plugin a state as an admin would.
     *
     * @param  InstalledPlugin  $plugin  The plugin.
     * @param  PluginState  $state  The state.
     */
    private function changeState(InstalledPlugin $plugin, PluginState $state): InstalledPlugin|Refusal
    {
        $administration = $this->app->make(PluginAdministration::class);

        return $this->actors->actingAs(FakeActorContext::person(), static fn (): InstalledPlugin|Refusal => DB::transaction(static fn (): InstalledPlugin|Refusal => $administration->changeState($plugin, $state)));
    }
}
