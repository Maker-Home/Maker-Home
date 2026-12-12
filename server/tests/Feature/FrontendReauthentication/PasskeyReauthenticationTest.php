<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendReauthentication;

use App\Enums\SignIn\SignInFactor;
use App\Support\SecondFactorPages\SecondPress;

/**
 * A reauthentication given with a passkey in a first-party frontend's dialog (docs/design.md SEC-59, R274,
 * API-13): a passkey of the frontend's address is offered with a challenge for that address, kept in the
 * browser's session that began it for its one answer; the answer gives the reauthentication; a challenge is answered
 * once, only in the browser that began it, and beginning again replaces it. A person whose passkeys all
 * belong to the server's address is told so and offered none. The passkey is a software authenticator
 * that signs each challenge anew, so nothing recorded is replayed.
 */
final class PasskeyReauthenticationTest extends FrontendReauthenticationTestCase
{
    public function test_a_passkey_of_the_frontends_address_is_offered_and_its_answer_gives_the_reauthentication_once(): void
    {
        $person = $this->people->withSignIn();
        $device = $this->passkeyAt($person, $this->frontend->origin);
        $browser = $this->browser(person: $person);
        $before = $browser['handle'];

        $begun = $this->begin($browser);
        $options = (array) $begun->json('passkeyOptions');
        $reauthenticationId = (string) $begun->json('id');
        $answer = $device->answer($options);
        $given = $this->dialog($browser, "/frontendReauthentications/{$reauthenticationId}/answers", ['way' => 'passkeyOrSecurityKey', 'answer' => $answer]);
        $this->travel(SecondPress::SECONDS + 1)->seconds();
        $next = (string) $this->begin($browser)->json('id');
        $replayed = $this->dialog($browser, "/frontendReauthentications/{$next}/answers", ['way' => 'passkeyOrSecurityKey', 'answer' => $answer]);

        $this->assertContains('passkeyOrSecurityKey', (array) $begun->json('ways'));
        $this->assertFalse($begun->json('elsewhere'));
        $this->assertSame((string) parse_url($this->frontend->origin, PHP_URL_HOST), $options['rpId'] ?? null, 'The challenge is for the frontend\'s address.');
        $given->assertStatus(204);
        $this->assertSame(SignInFactor::PasskeyOrSecurityKey, $this->reauthentication($reauthenticationId)->given_with);
        $this->assertSame($before, $browser['handle'], 'A reauthentication given with a second factor keeps the handle.');
        $this->assertNotSame($reauthenticationId, $next);
        $replayed->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->assertSame(['answer'], array_keys((array) $replayed->json('error.fields')));
        $this->assertNull($this->reauthentication($next)->given_at, 'An answer to a challenge already answered gives nothing.');
    }

    public function test_a_challenge_is_answered_only_in_the_browser_that_began_it_and_beginning_again_replaces_it(): void
    {
        $person = $this->people->withSignIn();
        $device = $this->passkeyAt($person, $this->frontend->origin);
        $browser = $this->browser(person: $person);
        $other = ['handle' => $this->frontends->signedInHandle($this->frontend, $browser['session'])] + $browser;

        $first = $this->begin($browser);
        $reauthenticationId = (string) $first->json('id');
        $replaced = (array) $first->json('passkeyOptions');
        $again = $this->begin($browser);
        $options = (array) $again->json('passkeyOptions');
        $elsewhere = $this->dialog($other, "/frontendReauthentications/{$reauthenticationId}/answers", ['way' => 'passkeyOrSecurityKey', 'answer' => $device->answer($options)]);
        $stale = $this->dialog($browser, "/frontendReauthentications/{$reauthenticationId}/answers", ['way' => 'passkeyOrSecurityKey', 'answer' => $device->answer($replaced)]);
        $this->assertNull($this->reauthentication($reauthenticationId)->given_at);
        $fresh = (array) $this->begin($browser)->json('passkeyOptions');
        $given = $this->dialog($browser, "/frontendReauthentications/{$reauthenticationId}/answers", ['way' => 'passkeyOrSecurityKey', 'answer' => $device->answer($fresh)]);

        $this->assertSame($reauthenticationId, (string) $again->json('id'), 'Begun again while it waits, it is the same reauthentication.');
        $this->assertNotSame($replaced['challenge'] ?? null, $options['challenge'] ?? null, 'Begun again, it has a new challenge.');
        foreach (['a browser that began no challenge' => $elsewhere, 'a challenge replaced' => $stale] as $what => $refused) {
            $refused->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
            $this->assertSame(['answer'], array_keys((array) $refused->json('error.fields')), $what);
        }
        $given->assertStatus(204);
        $this->assertSame(SignInFactor::PasskeyOrSecurityKey, $this->reauthentication($reauthenticationId)->given_with);
    }

    public function test_a_person_whose_passkeys_all_belong_to_the_servers_address_is_offered_none_and_told(): void
    {
        $person = $this->people->withSignIn();
        $this->passkeyAt($person, $this->serverOrigin());
        $this->recoveryCodes($person);
        $browser = $this->browser(person: $person);

        $begun = $this->begin($browser);

        $this->assertSame(['recoveryCode'], $begun->json('ways'));
        $this->assertNull($begun->json('passkeyOptions'));
        $this->assertTrue($begun->json('elsewhere'));
    }
}
