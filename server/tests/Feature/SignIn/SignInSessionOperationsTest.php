<?php

declare(strict_types=1);

namespace Tests\Feature\SignIn;

use App\Enums\SignIn\SignInSessionEnd;

/**
 * The operations listSignInSessions, endAllSignInSessions and endSignInSession (docs/design.md SEC-21,
 * SEC-10, D177): a person sees where they are signed in, ends one session or all of them, and every
 * token under each ends at once. Another person's sessions are answered as not found.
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
        $other = $this->callers->signedIn($signedIn['person']);

        $response = $this->callOperation('DELETE', '/api/v1/people/'.$signedIn['person']->public_id.'/signInSessions/'.$other['session']->public_id, headers: $signedIn['headers']);

        $response->assertStatus(204);
        $this->assertSame(SignInSessionEnd::EndedByPerson, $this->stored($other['session'])->end_reason);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $other['headers'])->assertStatus(401);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $signedIn['headers'])->assertStatus(200);
        $this->assertSame(1, $this->entries('signInSession', $other['session']->public_id, 'updated'));
    }

    public function test_signing_out_everywhere_ends_every_browser_and_no_personal_token(): void
    {
        $signedIn = $this->callers->signedIn();
        $other = $this->callers->signedIn($signedIn['person']);
        $personal = $this->callers->withPersonalToken($signedIn['person']);
        $stranger = $this->callers->signedIn();

        $response = $this->callOperation('DELETE', '/api/v1/people/'.$signedIn['person']->public_id.'/signInSessions', headers: $signedIn['headers']);

        $response->assertStatus(204);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $signedIn['headers'])->assertStatus(401);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $other['headers'])->assertStatus(401);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $personal['headers'])->assertStatus(200);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $stranger['headers'])->assertStatus(200);
        $this->assertSame(SignInSessionEnd::SignedOutEverywhere, $this->stored($other['session'])->end_reason);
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
}
