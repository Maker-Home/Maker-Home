<?php

declare(strict_types=1);

namespace Tests\Feature\SignInPages;

use App\Contracts\CallerIdentifier;
use App\Contracts\ReauthenticationVerifier;
use App\Contracts\SignIn\ReauthenticationRepository;
use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\SignIn\SignInFactor;
use App\Enums\SignIn\SignInSessionEnd;
use App\Models\SignIn\Client;
use App\Models\SignIn\Reauthentication as ReauthenticationRecord;
use App\Services\SignInPages\Passwords;
use App\Services\SignInPages\ReauthenticationWords;
use App\Support\Api\Caller;
use App\Support\SignInPages\SignInPagesNotices;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Once;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The page where a reauthentication is given (docs/design.md SEC-59, API-13, R37): it says in the server's
 * own words what is about to be done; the person of the session that asked proves with their password
 * or a new emailed link; the browser goes back to the address the client gave, with its state; and the
 * reauthentication counts for the operation and the record it was asked for and for no other. Only the browser
 * signed in to the session that asked gives it, so each test signs its browser in at the pages and has a
 * client get a token for that browser's session.
 */
final class ReauthenticationPageTest extends SignInPagesTestCase
{
    public function test_a_reauthentication_given_with_the_password_counts_for_its_operation_and_record_and_no_other(): void
    {
        $signedIn = $this->browserSignedIn();
        $asked = $this->ask($signedIn, 'changeClient', ['clientId' => 'ClientOne000000000000a']);
        $page = $this->browse('GET', (string) parse_url((string) $asked->json('reauthenticationAddress'), PHP_URL_PATH));
        $reauthentication = $this->app->make(ReauthenticationRepository::class)->findPendingForBrowser((string) $asked->json('id'), $signedIn['session']);
        $this->assertNotNull($reauthentication);

        $page->assertStatus(200)->assertSee($this->app->make(ReauthenticationWords::class)->action($reauthentication))->assertSee('ClientOne000000000000a');
        $given = $this->browse('POST', '/signIn/reauthentication/'.$reauthentication->public_id.'/password', ['password' => self::PASSWORD]);

        $this->assertSame($signedIn['client']->redirect_uris[0].'?state=state-of-the-sample-client', (string) $given->headers->get('Location'));
        $this->assertSame(SignInFactor::Password, (new ReauthenticationRecord)->newQuery()->whereKey($reauthentication->id)->firstOrFail()->given_with);
        $verifier = $this->app->make(ReauthenticationVerifier::class);
        $caller = $this->callerOf($signedIn['headers']);
        $this->assertFalse($verifier->hasReauthentication($caller, Reauthentication::Each, 'changeClient', ['ClientTwo000000000000a']), 'Not for another record.');
        $this->assertFalse($verifier->hasReauthentication($caller, Reauthentication::Each, 'removeClient', ['ClientOne000000000000a']), 'Not for another operation.');
        $this->assertTrue($verifier->hasReauthentication($caller, Reauthentication::Each, 'changeClient', ['ClientOne000000000000a']));
        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('GET', '/signIn/reauthentication/'.$reauthentication->public_id)), 'A reauthentication is given once.');
    }

    public function test_a_person_with_no_password_is_offered_only_the_emailed_link_as_the_dialog_offers_it(): void
    {
        $signedIn = $this->browserSignedIn();
        $asked = $this->ask($signedIn, 'registerClient', []);
        $this->assertTrue($this->app->make(Passwords::class)->forget($signedIn['person']));

        $page = $this->browse('GET', (string) parse_url((string) $asked->json('reauthenticationAddress'), PHP_URL_PATH));

        $page->assertStatus(200)->assertDontSee('reauthentication-password')->assertDontSee('/password"', false)->assertSee('Email me a link');
    }

    public function test_a_wrong_password_gives_no_reauthentication(): void
    {
        $signedIn = $this->browserSignedIn();
        $asked = $this->ask($signedIn, 'registerClient', []);
        $reauthenticationId = (string) $asked->json('id');

        $refused = $this->browse('POST', '/signIn/reauthentication/'.$reauthenticationId.'/password', ['password' => 'not the password at all']);

        $this->assertSame('/signIn/reauthentication/'.$reauthenticationId, $this->pathOf($refused));
        $this->follow($refused)->assertSee('That is not your password.');
        $this->assertNull((new ReauthenticationRecord)->newQuery()->where('public_id', $reauthenticationId)->firstOrFail()->given_at);
    }

    public function test_a_reauthentication_given_with_a_new_emailed_link_goes_back_to_the_client(): void
    {
        $signedIn = $this->browserSignedIn();
        $asked = $this->ask($signedIn, 'registerClient', []);
        $reauthenticationId = (string) $asked->json('id');

        $sent = $this->browse('POST', '/signIn/reauthentication/'.$reauthenticationId.'/link');
        $this->follow($sent)->assertSee('A link has been sent to your sign-in address.');
        $link = $this->linkSentTo(SignInPagesNotices::REAUTHENTICATION_LINK, $this->addressOf($signedIn['person']));
        $opened = $this->browse('GET', $link);
        $this->assertSame('/signIn/reauthenticationLink', $this->pathOf($opened));
        $this->follow($opened)->assertStatus(200)->assertSee('You are about to do this:');
        $this->assertNull((new ReauthenticationRecord)->newQuery()->where('public_id', $reauthenticationId)->firstOrFail()->given_at, 'Opening the link gives nothing.');
        $given = $this->browse('POST', '/signIn/reauthenticationLink');

        $this->assertSame($signedIn['client']->redirect_uris[0].'?state=state-of-the-sample-client', (string) $given->headers->get('Location'));
        $this->assertSame(SignInFactor::EmailedLink, (new ReauthenticationRecord)->newQuery()->where('public_id', $reauthenticationId)->firstOrFail()->given_with);
        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('GET', $link)));
    }

    public function test_a_reauthentication_of_an_ended_session_or_one_never_asked_is_answered_as_a_link_that_does_not_work(): void
    {
        $signedIn = $this->browserSignedIn();
        $asked = $this->ask($signedIn, 'registerClient', []);
        DB::transaction(function () use ($signedIn): void {
            $this->app->make(SignInSessionRepository::class)->end($signedIn['session'], SignInSessionEnd::SignedOut);
        });

        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('GET', '/signIn/reauthentication/'.$asked->json('id'))));
        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('GET', '/signIn/reauthentication/Nev3rAsked00000000000a')));
        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('POST', '/signIn/reauthentication/'.$asked->json('id').'/password', ['password' => self::PASSWORD])));
    }

    public function test_a_browser_not_signed_in_to_the_session_that_asked_gives_no_reauthentication_and_is_sent_back_to_sign_in(): void
    {
        $signedIn = $this->browserSignedIn();
        $asked = $this->ask($signedIn, 'registerClient', []);
        $reauthenticationId = (string) $asked->json('id');
        $this->cookie = null;
        $back = '/signedIn?'.http_build_query(['state' => 'state-of-the-sample-client', 'error' => 'signInNeeded']);

        $this->assertSame($back, $this->pathOf($this->browse('GET', '/signIn/reauthentication/'.$reauthenticationId)));
        $this->assertSame($back, $this->pathOf($this->browse('POST', '/signIn/reauthentication/'.$reauthenticationId.'/password', ['password' => self::PASSWORD])));
        $this->assertSame($back, $this->pathOf($this->browse('POST', '/signIn/reauthentication/'.$reauthenticationId.'/link')));
        $this->assertSame([], $this->notifier->sent, 'No link is sent for a browser not signed in to the session.');
        $this->assertNull((new ReauthenticationRecord)->newQuery()->where('public_id', $reauthenticationId)->firstOrFail()->given_at);
    }

    /**
     * Ask for a reauthentication through the operation.
     *
     * @param  array{client: Client, headers: array<string, string>}  $caller  The caller.
     * @param  string  $operationId  The operation.
     * @param  array<string, string>  $pathParameters  Its path parameters.
     * @return TestResponse<Response>
     */
    private function ask(array $caller, string $operationId, array $pathParameters): TestResponse
    {
        $asked = $this->callOperation('POST', '/api/v1/tokens/current/requestReauthentication', [
            'operationId' => $operationId,
            'pathParameters' => (object) $pathParameters,
            'returnAddress' => $caller['client']->redirect_uris[0],
            'state' => 'state-of-the-sample-client',
        ], $caller['headers']);
        $asked->assertStatus(201);

        return $asked;
    }

    /**
     * The caller some headers name.
     *
     * @param  array<string, string>  $headers  The headers.
     */
    private function callerOf(array $headers): Caller
    {
        Once::flush();
        $request = Request::create('/api/v1/clients', 'POST');
        foreach ($headers as $name => $value) {
            $request->headers->set($name, $value);
        }
        $caller = $this->app->make(CallerIdentifier::class)->identify($request);
        $this->assertInstanceOf(Caller::class, $caller);

        return $caller;
    }
}
