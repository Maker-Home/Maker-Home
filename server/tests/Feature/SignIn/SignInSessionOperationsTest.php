<?php

declare(strict_types=1);

namespace Tests\Feature\SignIn;

use App\Enums\SignIn\SignInSessionEnd;
use App\Models\Badges\BadgeEnrollment;
use App\Models\People\Person;
use App\Models\SignIn\Client;
use App\Models\SignIn\SignInSession;
use App\Services\Badges\BadgeEnrollments;
use Illuminate\Auth\SessionGuard;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\Support\Badges\PhoneKey;

/**
 * The operations listSignInSessions, endAllSignInSessions and endSignInSession (docs/design.md SEC-21,
 * SEC-10, D177, ACC-28, R30): a person sees where they are signed in, ends one session or all of them,
 * and every token under each ends at once; ending all of them revokes every phone of their badge, and
 * ending one revokes none; ending the session the call is made in is signing out. Another
 * person's sessions are answered as not found, whatever relationship of PRM-15 the caller has to them.
 */
final class SignInSessionOperationsTest extends SignInTestCase
{
    public function test_a_person_sees_their_live_browsers_with_the_current_one_marked(): void
    {
        $first = $this->callers->signedIn();
        $second = $this->callers->signedIn($first['person']);
        $ended = $this->callers->signedIn($first['person']);
        $this->callers->withPersonalToken($first['person']);
        $this->callOperation('DELETE', '/api/v1/people/'.$first['person']->public_id.'/signInSessions/'.$ended['session']->public_id, headers: $first['headers'])->assertStatus(204);

        $response = $this->callOperation('GET', '/api/v1/people/'.$first['person']->public_id.'/signInSessions', headers: $first['headers']);

        $response->assertStatus(200)->assertJsonPath('nextCursor', null)->assertJsonCount(2, 'items');
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame([$second['session']->public_id, $first['session']->public_id], array_column((array) $response->json('items'), 'id'));
        $this->assertSame([false, true], array_column((array) $response->json('items'), 'current'));
        $this->assertSame('Sample browser on a sample computer', $response->json('items.0.device'));
    }

    public function test_the_list_pages_by_cursor(): void
    {
        $first = $this->callers->signedIn();
        $this->callers->signedIn($first['person']);
        $this->callers->signedIn($first['person']);
        $path = '/api/v1/people/'.$first['person']->public_id.'/signInSessions';

        $page = $this->callOperation('GET', $path.'?limit=2', headers: $first['headers']);
        $next = $this->callOperation('GET', $path.'?limit=2&cursor='.urlencode((string) $page->json('nextCursor')), headers: $first['headers']);

        $page->assertStatus(200)->assertJsonCount(2, 'items');
        $next->assertStatus(200)->assertJsonCount(1, 'items')->assertJsonPath('nextCursor', null);
        $this->assertSame($first['session']->public_id, $next->json('items.0.id'));
    }

    public function test_another_persons_sessions_are_answered_as_not_found(): void
    {
        $signedIn = $this->callers->signedIn();
        $other = $this->callers->signedIn();
        $base = '/api/v1/people/'.$other['person']->public_id.'/signInSessions';

        $list = $this->callOperation('GET', $base, headers: $signedIn['headers']);
        $all = $this->callOperation('DELETE', $base, headers: $signedIn['headers']);
        $one = $this->callOperation('DELETE', $base.'/'.$other['session']->public_id, headers: $signedIn['headers']);
        $underOwn = $this->callOperation('DELETE', '/api/v1/people/'.$signedIn['person']->public_id.'/signInSessions/'.$other['session']->public_id, headers: $signedIn['headers']);
        $missing = $this->callOperation('DELETE', '/api/v1/people/'.$signedIn['person']->public_id.'/signInSessions/'.$this->callers->client()['client']->public_id, headers: $signedIn['headers']);

        foreach ([$list, $all, $one, $underOwn, $missing] as $response) {
            $response->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        }
        $this->assertSame($missing->getContent(), $underOwn->getContent());
        $this->assertNull($this->stored($other['session'])->ended_at);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $other['headers'])->assertStatus(200);
    }

    public function test_ending_one_session_ends_its_tokens_and_leaves_the_others(): void
    {
        $signedIn = $this->callers->signedIn();
        $other = $this->callers->signedIn($signedIn['person'], secondFactor: false);

        $response = $this->callOperation('DELETE', '/api/v1/people/'.$signedIn['person']->public_id.'/signInSessions/'.$other['session']->public_id, headers: $signedIn['headers']);

        $response->assertStatus(204);
        $this->assertSame(SignInSessionEnd::EndedByPerson, $this->stored($other['session'])->end_reason);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $other['headers'])->assertStatus(401);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $signedIn['headers'])->assertStatus(200);
        $this->assertSame(1, $this->entries('signInSession', $other['session']->public_id, 'updated'));
    }

    public function test_ending_the_session_the_call_is_made_in_signs_out_its_renewal_and_its_browser(): void
    {
        $signedIn = $this->callers->signedIn();
        $other = $this->callers->signedIn($signedIn['person']);
        $this->browserAt($signedIn['session'])->get($this->authorizeAddress($signedIn['client'], $signedIn['client']->redirect_uris[0]))
            ->assertStatus(302)->assertRedirectContains($signedIn['client']->redirect_uris[0].'?code=');

        $response = $this->callOperation('DELETE', '/api/v1/people/'.$signedIn['person']->public_id.'/signInSessions/'.$signedIn['session']->public_id, headers: $signedIn['headers']);

        $response->assertStatus(204);
        $this->assertSame(SignInSessionEnd::SignedOut, $this->stored($signedIn['session'])->end_reason);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $signedIn['headers'])->assertStatus(401);
        $this->tokenAddress([
            'grant_type' => 'refresh_token',
            'client_id' => $signedIn['client']->public_id,
            'client_secret' => $signedIn['secret'],
            'refresh_token' => $signedIn['refreshToken'],
        ])->assertStatus(400)->assertJsonPath('error', 'invalid_grant');
        $again = $this->browserAt($signedIn['session'])->get($this->authorizeAddress($signedIn['client'], $signedIn['client']->redirect_uris[0]));
        $again->assertStatus(302);
        $this->assertSame('/signIn', parse_url((string) $again->headers->get('Location'), PHP_URL_PATH), 'The browser is signed in no more.');
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $other['headers'])->assertStatus(200);
    }

    public function test_a_guardian_a_payer_and_another_adult_of_the_household_reach_none_of_the_person_s_sessions(): void
    {
        ['payer' => $payer, 'adult' => $adult, 'minor' => $minor] = $this->people->household();
        $callers = [
            'a guardian' => [$this->callers->signedIn($payer), $minor],
            'a payer' => [$this->callers->signedIn($payer), $adult],
            'another adult of the household' => [$this->callers->signedIn($adult), $payer],
        ];

        foreach ($callers as $relationship => [$caller, $subject]) {
            $session = $this->callers->signedIn($subject)['session'];
            $personal = $this->callers->withPersonalToken($subject)['session'];
            foreach ($this->operationsOn($subject, $session, $personal) as [$method, $path, $body]) {
                $this->callOperation($method, $path, $body, $caller['headers'])->assertStatus(404)->assertJsonPath('error.code', 'notFound');
            }
            $this->assertNull($this->stored($session)->ended_at, $relationship);
            $this->assertNull($this->stored($personal)->ended_at, $relationship);
        }
    }

    public function test_signing_out_everywhere_ends_every_browser_and_no_personal_token(): void
    {
        $signedIn = $this->callers->signedIn();
        $other = $this->callers->signedIn($signedIn['person']);
        $personal = $this->callers->withPersonalToken($signedIn['person']);
        $stranger = $this->callers->signedIn();
        $phones = [$this->phoneOf($signedIn['person']), $this->phoneOf($signedIn['person'])];
        $strangersPhone = $this->phoneOf($stranger['person']);

        $response = $this->callOperation('DELETE', '/api/v1/people/'.$signedIn['person']->public_id.'/signInSessions', headers: $signedIn['headers']);

        $response->assertStatus(204);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $signedIn['headers'])->assertStatus(401);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $other['headers'])->assertStatus(401);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $personal['headers'])->assertStatus(200);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $stranger['headers'])->assertStatus(200);
        $this->assertSame(SignInSessionEnd::SignedOutEverywhere, $this->stored($other['session'])->end_reason);
        foreach ($phones as $phone) {
            $this->assertNotNull((new BadgeEnrollment)->newQuery()->whereKey($phone->id)->value('revoked_at'), 'Every phone of theirs is revoked with the sessions (R30).');
            $entry = DB::table('audit_entries')->where('record_type', 'badgeEnrollment')->where('record_public_id', $phone->public_id)->where('action', 'updated')->sole();
            $this->assertSame([$signedIn['person']->public_id, 'endAllSignInSessions'], [$entry->actor_person_id, $entry->operation_id]);
        }
        $this->assertNull((new BadgeEnrollment)->newQuery()->whereKey($strangersPhone->id)->value('revoked_at'), 'Another person\'s phone is left as it is.');
    }

    public function test_ending_one_session_revokes_no_phone(): void
    {
        $signedIn = $this->callers->signedIn();
        $other = $this->callers->signedIn($signedIn['person']);
        $phone = $this->phoneOf($signedIn['person']);

        $this->callOperation('DELETE', '/api/v1/people/'.$signedIn['person']->public_id.'/signInSessions/'.$other['session']->public_id, headers: $signedIn['headers'])->assertStatus(204);

        $this->assertNull((new BadgeEnrollment)->newQuery()->whereKey($phone->id)->value('revoked_at'));
    }

    /**
     * A phone enrolled for a person's badge, through the badges part's own service.
     *
     * @param  Person  $person  Whose it is.
     */
    private function phoneOf(Person $person): BadgeEnrollment
    {
        $enrollment = $this->app->make(BadgeEnrollments::class)->enroll($person, PhoneKey::make()->publicKey(), 'Sample phone');
        $this->assertInstanceOf(BadgeEnrollment::class, $enrollment);

        return $enrollment;
    }

    public function test_each_refuses_an_undeclared_field_and_a_personal_token(): void
    {
        $signedIn = $this->callers->signedIn();
        $personal = $this->callers->withPersonalToken($signedIn['person']);
        $base = '/api/v1/people/'.$signedIn['person']->public_id.'/signInSessions';

        $this->callOperation('GET', $base.'?device=x', headers: $signedIn['headers'])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['device']]]);
        $this->callOperation('DELETE', $base.'?keepCurrent=1', headers: $signedIn['headers'])->assertStatus(400);
        $this->callOperation('DELETE', $base.'/'.$signedIn['session']->public_id, ['now' => true], $signedIn['headers'])->assertStatus(400);
        $this->callOperation('GET', $base, headers: $personal['headers'])->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->callOperation('DELETE', $base, headers: $personal['headers'])->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $signedIn['headers'])->assertStatus(200);
    }

    /**
     * Every operation of the tag on one person's sessions and personal tokens, as a caller would send it.
     *
     * @param  Person  $person  The person the path names.
     * @param  SignInSession  $session  One of their browsers' sessions.
     * @param  SignInSession  $personal  One of their personal tokens.
     * @return list<array{0: string, 1: string, 2: ?array<string, mixed>}>
     */
    private function operationsOn(Person $person, SignInSession $session, SignInSession $personal): array
    {
        $base = '/api/v1/people/'.$person->public_id;

        return [
            ['GET', $base.'/signInSessions', null],
            ['DELETE', $base.'/signInSessions', null],
            ['DELETE', $base.'/signInSessions/'.$session->public_id, null],
            ['GET', $base.'/personalTokens', null],
            ['POST', $base.'/personalTokens', ['name' => 'Not theirs to make']],
            ['DELETE', $base.'/personalTokens/'.$personal->public_id, null],
        ];
    }

    /**
     * The test client as a browser signed in to a session at the sign-in pages, the way the session guard
     * keeps it: the session's id in the browser session, read through the user provider at each request.
     *
     * @param  SignInSession  $session  The session.
     */
    private function browserAt(SignInSession $session): static
    {
        // A guard keeps the user it found for the rest of the application, and the route keeps the
        // controller that holds the guard, so each visit starts afresh, as a new request does.
        $this->app->make('auth')->forgetGuards();
        $this->app->make('router')->getRoutes()->getByName('passport.authorizations.authorize')?->flushController();

        return $this->withSession(['login_signIn_'.sha1(SessionGuard::class) => $session->getAuthIdentifier()]);
    }

    /**
     * The authorization address a client sends a browser to, with an S256 challenge.
     *
     * @param  Client  $client  The client.
     * @param  string  $returnAddress  Its registered return address.
     */
    private function authorizeAddress(Client $client, string $returnAddress): string
    {
        return '/oauth/authorize?'.http_build_query([
            'response_type' => 'code',
            'client_id' => $client->public_id,
            'redirect_uri' => $returnAddress,
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', Str::random(64), true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            'state' => 'state-'.Str::random(16),
            'scope' => 'everything',
        ]);
    }
}
