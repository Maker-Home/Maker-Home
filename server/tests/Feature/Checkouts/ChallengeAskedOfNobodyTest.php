<?php

declare(strict_types=1);

namespace Tests\Feature\Checkouts;

use App\Console\Commands\Test\FrontendCredentials;
use App\Contracts\Payments\CheckoutAttempt;
use App\Contracts\Payments\CheckoutGuard;
use App\Enums\Catalogue\Permission;
use App\Enums\Integrations\Capability;
use App\Services\Checkouts\Checkouts;
use App\Support\CheckoutGuard\CheckoutGuardSettings;
use App\Support\Integrations\InstalledPlugin;
use Database\Fixtures\FrontendFixture;
use Tests\Support\CheckoutGuard\GuardWindows;
use Tests\Support\CheckoutGuard\TestChallengePlugin;
use Tests\Support\IntegrationKeys\KeysAlone;

/**
 * Who is asked the challenge while public checkout asks one (docs/design.md SEC-12, SEC-15, API-18,
 * API-22): only a caller who is nobody. An integration key that holds the permission starts a checkout of
 * another person's invoice with no answer, and so does a personal token whose person may; a checkout the
 * key started and that was declined is tried again by the key with no answer, and by a caller who is
 * nobody only with one. The organization's answer says a challenge is required of the caller who is nobody
 * alone, so a public page reads the challenge only then. The frontend's key that states a visitor's address
 * stands for that visitor and is asked; the same key calling for itself is not. Money moves, so each of these fails without the guard's rule.
 *
 * The guard's state is one for the whole server, so the test sets itself days before now, where no other
 * test of the run counts: every public form together reaches the challenge's number there, below the
 * pause's, through a challenge plugin of the test's own, the only one in use.
 */
final class ChallengeAskedOfNobodyTest extends CheckoutsTestCase
{
    /** What a key or a person holds to pay any invoice for its payer. */
    private const array PAYS = [Permission::MoneyInvoicePay, Permission::MoneyCheckoutCreate, Permission::MembersPersonView, Permission::MembersPersonPhotoView, Permission::MembersPrivatePhotoView];

    public function test_a_key_and_a_personal_token_are_never_asked_and_a_caller_who_is_nobody_is(): void
    {
        $plugin = $this->challenged();
        $made = KeysAlone::make($this->app, $this->people, self::PAYS);
        [$admin] = $this->signedIn(self::PAYS);
        $token = $this->callers->withPersonalToken($admin)['headers'];

        $byKey = $this->start($this->ledgerRows->invoice($this->people->person(), [800]), $plugin, KeysAlone::headers($made))->assertStatus(201);
        $this->start($this->ledgerRows->invoice($this->people->person(), [900]), $plugin, $token)->assertStatus(201);
        $this->callOperation('GET', '/api/v1/checkoutState', headers: KeysAlone::headers($made))->assertStatus(200)
            ->assertJsonPath('state', 'challenged')->assertJsonPath('challenge', null);
        $this->callOperation('GET', '/api/v1/checkoutState', headers: $token)->assertStatus(200)->assertJsonPath('challenge', null);
        $this->callOperation('GET', '/api/v1/checkoutState')->assertStatus(200)->assertJsonPath('state', 'challenged')
            ->assertJsonPath('challenge.parameters.siteKey', 'sampleSiteKey');
        $this->callOperation('GET', '/api/v1/organization')->assertStatus(200)->assertJsonPath('checkoutChallengeRequired', true);
        $this->callOperation('GET', '/api/v1/organization', headers: KeysAlone::headers($made))->assertStatus(200)->assertJsonPath('checkoutChallengeRequired', false);
        $this->callOperation('GET', '/api/v1/organization', headers: $token)->assertStatus(200)->assertJsonPath('checkoutChallengeRequired', false);

        $id = (string) $byKey->json('checkout.id');
        $secret = (string) $byKey->json('secret');
        $this->complete($id, $secret, 'payerMustAct')->assertStatus(202);
        $this->work();

        $this->callOperationFromRead('POST', '/api/v1/checkouts/'.$id.'/retry', ['secret' => $secret])->assertStatus(422)->assertJsonPath('error.code', 'challengeNeeded');
        $this->callOperationFromRead('POST', '/api/v1/checkouts/'.$id.'/retry', ['secret' => $secret], KeysAlone::headers($made))->assertStatus(200);
    }

    public function test_the_frontends_key_stating_a_visitors_address_is_asked_and_the_same_key_calling_for_itself_is_not(): void
    {
        $plugin = $this->challenged();
        $made = KeysAlone::make($this->app, $this->people, self::PAYS);
        $given = FrontendCredentials::fresh();
        $this->app->make(FrontendFixture::class)->registered($given->clientId, $given->clientSecret, $given->frontendKey, 'https://frontend-'.bin2hex(random_bytes(4)).'.example.org/signIn/return');
        $started = $this->start($this->ledgerRows->invoice($this->people->person(), [800]), $plugin, KeysAlone::headers($made))->assertStatus(201);
        $id = (string) $started->json('checkout.id');
        $secret = (string) $started->json('secret');
        $this->complete($id, $secret, 'payerMustAct')->assertStatus(202);
        $this->work();
        $frontend = ['MH-Integration-Key' => $given->frontendKey];

        $this->callOperationFromRead('POST', '/api/v1/checkouts/'.$id.'/retry', ['secret' => $secret], [...$frontend, 'MH-Caller-Address' => '198.51.100.77'])
            ->assertStatus(422)->assertJsonPath('error.code', 'challengeNeeded');
        $this->callOperationFromRead('POST', '/api/v1/checkouts/'.$id.'/retry', ['secret' => $secret], $frontend)->assertStatus(200);
    }

    /**
     * Put a challenge on every public checkout, in a window of the guard's of its own: the fake payment
     * plugin and a challenge plugin of the test's own in use, and every public form together at the
     * challenge's number.
     *
     * @return InstalledPlugin The payment plugin.
     */
    private function challenged(): InstalledPlugin
    {
        $this->travelTo(GuardWindows::next());
        TestChallengePlugin::$refusing = false;
        $challenge = $this->folders->place([
            'capability' => Capability::ChallengeInterface->value,
            'contractVersion' => '1',
            'class' => TestChallengePlugin::class,
            'abilities' => [],
            'settings' => [],
            'leastAuthority' => 'Nothing outside this process.',
            'services' => [],
            'webhook' => null,
            'local' => true,
        ]);
        $plugin = $this->fakePlugin();
        $this->enable($challenge);
        foreach ([CheckoutGuard::class, Checkouts::class] as $holdsRegistry) {
            $this->app->forgetInstance($holdsRegistry);
        }
        $guard = $this->app->make(CheckoutGuard::class);
        for ($i = 0; $i < CheckoutGuardSettings::DEFAULT_CHALLENGE_DECLINES; $i++) {
            $guard->noteOutcome('declined-'.bin2hex(random_bytes(6)), new CheckoutAttempt('198.51.100.'.($i + 1)), null, false);
        }

        return $plugin;
    }
}
