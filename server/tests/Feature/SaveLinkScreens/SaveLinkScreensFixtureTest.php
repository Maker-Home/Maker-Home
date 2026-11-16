<?php

declare(strict_types=1);

namespace Tests\Feature\SaveLinkScreens;

use Database\Fixtures\SaveLinkScreensFixture;
use Tests\Feature\Checkouts\CheckoutsTestCase;

/**
 * What the browser specs of the link that saves a card stand on: a member asked to save a card, who holds
 * none, and a link whose secret, exchanged through the API, starts the checkout that saves one for them.
 */
final class SaveLinkScreensFixtureTest extends CheckoutsTestCase
{
    /** A password long enough for any account. */
    private const string PASSWORD = 'aSaveLinkScreensPasswordLongEnough';

    public function test_its_link_exchanges_for_a_token_that_starts_the_checkout_saving_a_card_for_its_member(): void
    {
        $plugin = $this->fakePlugin();
        $made = $this->app->make(SaveLinkScreensFixture::class)->saveLink(self::PASSWORD);
        $this->assertStringStartsWith('/saveCard?link=', $made['saveLink']);
        $secret = rawurldecode(substr($made['saveLink'], strlen('/saveCard?link=')));

        $exchanged = $this->callOperation('POST', '/api/v1/linkExchanges', ['secret' => $secret])->assertStatus(201)
            ->assertJsonPath('type', 'saveMethod')->assertJsonPath('recordId', $made['requestId']);
        $started = $this->callOperation('POST', '/api/v1/methodRequests/current/checkouts', ['pluginId' => $plugin->id->value], ['Authorization' => 'Bearer '.$exchanged->json('token')])->assertStatus(201);

        $this->assertSame($made['person']->id, $this->checkoutOf((string) $started->json('checkout.id'))->person_id);
    }
}
