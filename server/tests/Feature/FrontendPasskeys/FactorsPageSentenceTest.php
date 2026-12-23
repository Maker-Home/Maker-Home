<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendPasskeys;

use App\Services\IntegrationKeys\IntegrationKeyService;
use Illuminate\Support\Facades\DB;
use Tests\Feature\SecondFactorPages\SecondFactorPagesTestCase;
use Tests\Support\FirstParty\MarkedFrontends;

/**
 * The server's own factors page says, while a first-party frontend signs people in, that a passkey made there
 * works only there (SEC-2, R274, API-13).
 */
final class FactorsPageSentenceTest extends SecondFactorPagesTestCase
{
    public function test_the_page_says_a_passkey_made_here_works_only_here_while_a_marked_key_works_and_not_otherwise(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $this->signInWithPassword($this->addressOf($person));
        $keys = $this->app->make(IntegrationKeyService::class);
        $frontend = $this->app->make(MarkedFrontends::class)->make();

        $page = $this->browse('GET', '/signIn/security/secondFactor');

        $page->assertStatus(200)->assertSee('data-testid="passkey-here-only"', false)->assertSee('Register a passkey or security key');

        // The run's other tests share this database and keep their marked keys, so every one is revoked
        // inside a transaction that is rolled back: the world without a marked key is this test's alone.
        DB::beginTransaction();
        try {
            foreach ($keys->liveFrontendKeys() as $key) {
                if ($key->client_id !== null) {
                    $keys->revoke($key);
                }
            }
            $this->assertFalse($keys->anyMarkedKeyLive(), 'No marked key works now, '.$frontend->key->public_id.' among them.');

            $this->browse('GET', '/signIn/security/secondFactor')->assertStatus(200)->assertDontSee('data-testid="passkey-here-only"', false)->assertSee('Register a passkey or security key');
        } finally {
            DB::rollBack();
        }
    }
}
