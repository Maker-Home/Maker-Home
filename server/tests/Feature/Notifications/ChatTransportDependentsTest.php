<?php

declare(strict_types=1);

namespace Tests\Feature\Notifications;

use App\Contracts\Notifications\ChatAccounts;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\ProviderState;
use App\Enums\Notifications\TiedBy;
use App\Services\Integrations\ProviderAdministration;
use App\Services\Integrations\ProviderFolders;
use App\Support\Integrations\InstalledProvider;
use App\Support\Refusal;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;

/**
 * A chat transport people's accounts are tied to still depends on being there (docs/design.md INT-15,
 * SLK-2): it is not switched off until they are untied, or until it is history only, when its ties are
 * about the past; one being wound down takes no new tie; one that no longer fits is handed to nothing, so
 * it is wound down and switched off whatever is tied to it (R213).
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

    public function test_a_chat_transport_wound_down_to_history_only_is_switched_off_with_its_accounts_kept_as_the_past(): void
    {
        $chat = $this->transport(['carriesChat']);
        $person = $this->people->person();
        $this->tieChat($person, $chat);

        $this->assertInstanceOf(InstalledProvider::class, $this->changeState($chat, ProviderState::Closing));
        $whileClosing = $this->switchOff($this->provider($chat->name()));
        $this->assertInstanceOf(InstalledProvider::class, $this->changeState($this->provider($chat->name()), ProviderState::HistoryOnly));
        $switched = $this->switchOff($this->provider($chat->name()));

        $this->assertInstanceOf(Refusal::class, $whileClosing, 'Closing, it still serves the accounts tied to it.');
        $this->assertInstanceOf(InstalledProvider::class, $switched);
        $this->assertSame(ProviderState::Off, $switched->state);
        $this->assertSame(1, count($this->app->make(ChatAccounts::class)->of($person)), 'The tie is kept, as a fact about the past.');
    }

    public function test_a_chat_transport_that_no_longer_fits_is_wound_down_and_switched_off_with_accounts_tied_to_it(): void
    {
        $chat = $this->transport(['carriesChat']);
        $person = $this->people->person();
        $this->tieChat($person, $chat);
        $manifest = $this->folders->root.'/'.$chat->name().'/manifest.json';
        $fields = (array) json_decode((string) file_get_contents($manifest), true);
        file_put_contents($manifest, (string) json_encode([...$fields, 'contractVersion' => '9']));
        $this->app->make(ProviderFolders::class)->readAgain();
        $this->assertNotNull($this->provider($chat->name())->unfit);

        $historyOnly = $this->changeState($this->provider($chat->name()), ProviderState::HistoryOnly);
        $switched = $this->switchOff($this->provider($chat->name()));

        $this->assertInstanceOf(InstalledProvider::class, $historyOnly, 'A transport that does not fit is handed to nothing, so it may be wound down.');
        $this->assertInstanceOf(InstalledProvider::class, $switched, 'Nothing depends on a transport handed to nothing, so it may be switched off.');
        $this->assertSame(ProviderState::Off, $switched->state);
    }

    public function test_a_chat_transport_being_wound_down_takes_no_new_account(): void
    {
        $chat = $this->transport(['carriesChat']);
        $this->assertInstanceOf(InstalledProvider::class, $this->changeState($chat, ProviderState::Closing));
        $person = $this->people->person();

        $refused = DB::transaction(fn (): mixed => $this->app->make(ChatAccounts::class)->tie($person, $this->provider($chat->name()), 'U'.strtoupper(bin2hex(random_bytes(5))), TiedBy::Hand));

        $this->assertInstanceOf(Refusal::class, $refused);
        $this->assertSame(RefusalCode::ChatTransportWindingDown, $refused->code);
        $this->assertSame([], $this->app->make(ChatAccounts::class)->of($person));
    }

    /**
     * Give a provider a state as an admin would.
     *
     * @param  InstalledProvider  $provider  The provider.
     * @param  ProviderState  $state  The state.
     */
    private function changeState(InstalledProvider $provider, ProviderState $state): InstalledProvider|Refusal
    {
        $administration = $this->app->make(ProviderAdministration::class);

        return $this->actors->actingAs(FakeActorContext::person(), static fn (): InstalledProvider|Refusal => DB::transaction(static fn (): InstalledProvider|Refusal => $administration->changeState($provider, $state)));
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
