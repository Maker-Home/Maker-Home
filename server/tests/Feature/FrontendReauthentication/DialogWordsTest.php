<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendReauthentication;

use App\Services\SecondFactor\SecondFactorService;

/**
 * What the dialog of a reauthentication says is about to be done for a person's own security (docs/design.md
 * SEC-59, D200): each action that asks a reauthentication is said as the plain action a person takes, and one of
 * their own apps or passkeys is named by the name they gave it, never by its id. Another person's factor,
 * and an id that names none, are named by the id alike, so the words tell nobody whose a factor is.
 */
final class DialogWordsTest extends FrontendReauthenticationTestCase
{
    public function test_each_action_of_a_persons_own_security_is_said_as_the_plain_action(): void
    {
        $browser = $this->browser(secondFactor: true);
        $person = $browser['person'];
        $factors = $this->app->make(SecondFactorService::class);
        $app = $factors->authenticatorsOf($person)[0];
        $this->passkeyAt($person, $this->frontend->origin);
        $passkeyId = $factors->passkeysOf($person)[0]->public_id;
        $own = ['personId' => $person->public_id];
        $actions = [
            'changeOwnPassword' => [$own, 'Change your password.'],
            'requestOwnSignInAddressChange' => [$own, 'Change your sign-in address.'],
            'beginAuthenticatorSetUp' => [$own, 'Set up an authenticator app.'],
            'removeAuthenticator' => [$own + ['authenticatorId' => $app->public_id], 'Remove an authenticator app.'],
            'makeRecoveryCodes' => [$own, 'Make new recovery codes.'],
            'beginPasskeySetUp' => [$own, 'Set up a passkey or security key.'],
            'removePasskey' => [$own + ['passkeyId' => $passkeyId], 'Remove a passkey or security key.'],
        ];

        foreach ($actions as $operationId => [$parameters, $words]) {
            $this->assertSame($words, $this->begin($browser, $operationId, $parameters)->json('action'), $operationId);
        }
    }

    public function test_an_app_or_a_passkey_of_ones_own_is_named_by_its_name_and_anyone_elses_by_its_id(): void
    {
        $browser = $this->browser(secondFactor: true);
        $person = $browser['person'];
        $factors = $this->app->make(SecondFactorService::class);
        $app = $factors->authenticatorsOf($person)[0];
        $this->passkeyAt($person, $this->frontend->origin);
        $passkey = $factors->passkeysOf($person)[0];
        $other = $this->browser(secondFactor: true)['person'];
        $theirs = $factors->authenticatorsOf($other)[0];
        $nobody = str_repeat('a', strlen($theirs->public_id));

        $ownApp = $this->begin($browser, 'removeAuthenticator', ['personId' => $person->public_id, 'authenticatorId' => $app->public_id]);
        $ownPasskey = $this->begin($browser, 'removePasskey', ['personId' => $person->public_id, 'passkeyId' => $passkey->public_id]);
        $theirApp = $this->begin($browser, 'removeAuthenticator', ['personId' => $person->public_id, 'authenticatorId' => $theirs->public_id]);
        $noApp = $this->begin($browser, 'removeAuthenticator', ['personId' => $person->public_id, 'authenticatorId' => $nobody]);

        $this->assertSame([$person->public_id, "Your authenticator app \u{201C}{$app->name}\u{201D}"], $ownApp->json('records'));
        $this->assertSame([$person->public_id, "Your passkey or security key \u{201C}{$passkey->name}\u{201D}"], $ownPasskey->json('records'));
        $this->assertSame([$person->public_id, $theirs->public_id], $theirApp->json('records'), 'Another person\'s app is named by its id.');
        $this->assertSame([$person->public_id, $nobody], $noApp->json('records'), 'An id that names no app is named the same way.');
    }
}
