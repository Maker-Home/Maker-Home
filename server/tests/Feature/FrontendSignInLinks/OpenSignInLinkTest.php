<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSignInLinks;

use App\Enums\SignInPages\LinkType;
use App\Services\SignInPages\Passwords;
use App\Services\SignInPages\SignInFlows;
use App\Services\SignInPages\SignInLinks;
use App\Support\FirstParty\FirstPartyCall;
use App\Support\SignInPages\SignInPagesNotices;
use Tests\ApiTestCase;

/**
 * The operation openSignInLink (docs/design.md SEC-20, SEC-32, R96, R191): a sign-in link or a reset
 * link that landed on the frontend is opened and kept for the browser, and the answer says whose it is,
 * whose sign-in a press replaces, and for a reset link how long the password must be, as the server's
 * page says it, with nothing used; a secret that opens nothing, a link of a type the frontend does not
 * open and a field the operation does not declare are each refused.
 */
final class OpenSignInLinkTest extends FrontendSignInLinksTestCase
{
    public function test_a_sign_in_link_is_opened_and_says_whose_it_is_with_nothing_used(): void
    {
        $person = $this->people->withSignIn();
        $secret = $this->linkFor($this->addressOf($person), 'signIn', SignInPagesNotices::SIGN_IN_LINK);

        $response = $this->pass('openedLinks', ['secret' => $secret]);

        $response->assertStatus(200);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $openingId = $response->json('openingId');
        $this->assertIsString($openingId);
        $this->assertMatchesRegularExpression('/^[0-9A-Za-z]{22}$/', $openingId, 'An opening is named by a public id.');
        $this->assertSame([
            'type' => 'signIn',
            'name' => $person->display_name,
            'signInAddress' => $this->addressOf($person),
            'replaces' => null,
            'minPasswordLength' => null,
            'suggestedPasswordLength' => null,
            'secondFactorFirst' => false,
            'openingId' => $openingId,
        ], ApiTestCase::withoutTags($response->json()));
        $this->assertNull($this->linkOf($secret)->used_at, 'Opening never acts.');
        $this->assertSame([], $this->openSessionsOf($person));
        $again = $this->pass('openedLinks', ['secret' => $secret], $this->handleOf($response));
        $again->assertStatus(200);
        $this->assertNotSame($openingId, $again->json('openingId'), 'Each opening has an id of its own, even of the same link.');
    }

    public function test_a_reset_link_says_how_long_the_password_must_be(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $secret = $this->linkFor($this->addressOf($person), 'passwordReset', SignInPagesNotices::RESET_LINK);
        $passwords = $this->app->make(Passwords::class);

        $response = $this->pass('openedLinks', ['secret' => $secret]);

        $response->assertStatus(200)
            ->assertJsonPath('type', 'passwordReset')
            ->assertJsonPath('name', $person->display_name)
            ->assertJsonPath('minPasswordLength', $passwords->minPasswordLength($person))
            ->assertJsonPath('suggestedPasswordLength', $passwords->suggestedPasswordLength($person))
            ->assertJsonPath('secondFactorFirst', false);
        $this->assertNull($this->linkOf($secret)->used_at);
    }

    public function test_a_link_opened_in_a_browser_signed_in_as_someone_else_says_whose_sign_in_a_press_replaces(): void
    {
        $signedIn = $this->people->withSignIn();
        $handle = $this->frontends->signedInHandle($this->frontend, $this->callers->signedIn($signedIn)['session']);
        $person = $this->people->withSignIn();
        $issued = $this->app->make(SignInLinks::class)->issue($person, LinkType::SignIn);

        $this->pass('openedLinks', ['secret' => self::secretOf($issued->address)], $handle)
            ->assertStatus(200)->assertJsonPath('name', $person->display_name)->assertJsonPath('replaces', $signedIn->display_name);
    }

    public function test_a_secret_that_opens_nothing_and_a_link_of_another_type_are_refused_alike(): void
    {
        $person = $this->people->withSignIn();
        $used = $this->app->make(SignInLinks::class)->issue($person, LinkType::SignIn);
        $this->press($this->opened(self::secretOf($used->address)))->assertStatus(200);
        $setUp = $this->app->make(SignInLinks::class)->issue($person, LinkType::SetUp);

        $answers = [
            $this->pass('openedLinks', ['secret' => str_repeat('A', 43)]),
            $this->pass('openedLinks', ['secret' => 'not even the form of one']),
            $this->pass('openedLinks', ['secret' => self::secretOf($used->address)]),
            $this->pass('openedLinks', ['secret' => self::secretOf($setUp->address)]),
        ];

        foreach ($answers as $answer) {
            $answer->assertStatus(422)->assertJsonPath('error.code', 'linkNotWorking')->assertJsonPath('error.message', SignInFlows::LINK_NOT_WORKING);
        }
        $this->assertNull($this->linkOf(self::secretOf($setUp->address))->used_at, 'A set-up link stays for the server\'s pages.');
    }

    public function test_an_undeclared_input_field_is_refused_and_nothing_is_opened(): void
    {
        $person = $this->people->withSignIn();
        $issued = $this->app->make(SignInLinks::class)->issue($person, LinkType::SignIn);

        $refused = $this->pass('openedLinks', ['secret' => self::secretOf($issued->address), 'type' => 'signIn']);

        $refused->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['type']]]);
        $this->assertNull($refused->headers->get(FirstPartyCall::HANDLE_HEADER), 'A refused opening keeps no browser.');
        $this->press($this->frontends->handle($this->frontend))->assertStatus(422)->assertJsonPath('error.code', 'linkNotWorking');
    }
}
