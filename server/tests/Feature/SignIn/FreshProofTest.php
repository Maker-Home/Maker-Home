<?php

declare(strict_types=1);

namespace Tests\Feature\SignIn;

use App\Contracts\CallerIdentifier;
use App\Contracts\FreshProofVerifier;
use App\Contracts\SignIn\FreshProofs;
use App\Enums\Catalogue\FreshProof;
use App\Enums\SignIn\SignInFactor;
use App\Models\SignIn\Client;
use App\Models\SignIn\FreshProof as FreshProofRecord;
use App\Support\Api\Caller;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Once;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Fresh proofs (docs/design.md SEC-59, API-13, API-24) and the operation requestFreshProof: a client
 * asks for a proof for one operation and its records, the person gives it on the sign-in pages, and it
 * is recorded on the token's sign-in session. One given for an operation that asks each time counts for
 * one call of it on those records, used up as that call commits; any given within the setting is a
 * recent proof; a token that cannot give a proof, a personal token's, never has one.
 */
final class FreshProofTest extends SignInTestCase
{
    public function test_a_proof_is_asked_for_with_the_page_to_give_it_on_and_its_time(): void
    {
        $signedIn = $this->callers->signedIn();
        $this->settings->set('freshProofRequestSeconds', 600);

        $response = $this->ask($signedIn, 'changeClient', ['clientId' => $signedIn['client']->public_id]);

        $response->assertStatus(201);
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertSame(url('/signIn/freshProof/'.$response->json('id')), $response->json('proofAddress'));
        $this->assertSame(now()->utc()->addMinutes(10)->format('Y-m-d\TH:i'), substr((string) $response->json('expiresAt'), 0, 16));
        $proof = (new FreshProofRecord)->newQuery()->where('public_id', $response->json('id'))->firstOrFail();
        $this->assertSame($signedIn['session']->id, $proof->sign_in_session_id);
        $this->assertSame([$signedIn['client']->public_id], $proof->record_ids);
        $this->assertSame(1, $this->entries('freshProof', $proof->public_id, 'created'));
    }

    public function test_a_proof_is_refused_for_an_operation_that_asks_none_and_an_address_not_registered(): void
    {
        $signedIn = $this->callers->signedIn();

        $this->ask($signedIn, 'listClients', [])->assertStatus(422)->assertJsonPath('error.code', 'noProofAsked');
        $this->ask($signedIn, 'noSuchOperation', [])->assertStatus(422)->assertJsonPath('error.code', 'noProofAsked');
        $this->ask($signedIn, 'registerClient', [], 'https://elsewhere.example.org/back')->assertStatus(422)->assertJsonPath('error.code', 'returnAddressRefused');
        $this->ask($signedIn, 'changeClient', [])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['pathParameters']]]);
        $this->ask($signedIn, 'registerClient', ['clientId' => 'x'])->assertStatus(400);
        $this->assertSame(0, (new FreshProofRecord)->newQuery()->where('sign_in_session_id', $signedIn['session']->id)->count());
    }

    public function test_asking_refuses_an_undeclared_field_a_personal_token_and_no_token(): void
    {
        $signedIn = $this->callers->signedIn();
        $personal = $this->callers->withPersonalToken($signedIn['person']);
        $body = ['operationId' => 'registerClient', 'pathParameters' => (object) [], 'returnAddress' => $signedIn['client']->redirect_uris[0], 'state' => 'state-of-the-sample-client'];

        $this->callOperation('POST', '/api/v1/freshProofRequests', [...$body, 'factor' => 'password'], $signedIn['headers'])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['factor']]]);
        $this->callOperation('POST', '/api/v1/freshProofRequests', $body, $personal['headers'])->assertStatus(403)->assertJsonPath('error.code', 'scopeExcludes');
        $this->callOperation('POST', '/api/v1/freshProofRequests', $body)->assertStatus(401);
    }

    public function test_a_proof_given_counts_once_for_its_operation_and_records_and_nothing_else(): void
    {
        $signedIn = $this->callers->signedIn();
        $verifier = $this->app->make(FreshProofVerifier::class);
        $this->give($this->ask($signedIn, 'changeClient', ['clientId' => 'ClientOne000000000000a']));
        $caller = $this->callerOf($signedIn['headers']);

        $this->assertFalse($verifier->hasProof($caller, FreshProof::Each, 'changeClient', ['ClientTwo000000000000a']));
        $this->assertFalse($verifier->hasProof($caller, FreshProof::Each, 'registerClient', []));
        $this->assertTrue($verifier->hasProof($caller, FreshProof::Each, 'changeClient', ['ClientOne000000000000a']));
        DB::transaction(static fn (): bool => true);

        $this->assertFalse($verifier->hasProof($caller, FreshProof::Each, 'changeClient', ['ClientOne000000000000a']), 'It was used by the call that committed.');
        $this->assertTrue($verifier->hasProof($caller, FreshProof::Recent, 'anyOperation', []), 'It still counts as recent.');
    }

    public function test_a_call_that_rolls_back_leaves_its_proof_unused(): void
    {
        $signedIn = $this->callers->signedIn();
        $verifier = $this->app->make(FreshProofVerifier::class);
        $this->give($this->ask($signedIn, 'registerClient', []));
        $caller = $this->callerOf($signedIn['headers']);

        $this->assertTrue($verifier->hasProof($caller, FreshProof::Each, 'registerClient', []));
        DB::beginTransaction();
        DB::rollBack();
        DB::transaction(static fn (): bool => true);

        $this->assertTrue($verifier->hasProof($caller, FreshProof::Each, 'registerClient', []), 'The call that named it never committed.');
    }

    public function test_a_proof_counts_only_within_its_time_and_one_not_given_never_does(): void
    {
        $signedIn = $this->callers->signedIn();
        $verifier = $this->app->make(FreshProofVerifier::class);
        $caller = $this->callerOf($signedIn['headers']);
        $asked = $this->ask($signedIn, 'registerClient', []);
        $this->assertFalse($verifier->hasProof($caller, FreshProof::Recent, 'registerClient', []));
        $this->assertFalse($verifier->hasProof($caller, FreshProof::Each, 'registerClient', []));
        $this->give($asked);
        $this->settings->set('freshProofSeconds', 300);

        $this->travel(301)->seconds();

        $caller = $this->callerOf($signedIn['headers']);
        $this->assertFalse($verifier->hasProof($caller, FreshProof::Recent, 'registerClient', []));
        $this->assertFalse($verifier->hasProof($caller, FreshProof::Each, 'registerClient', []));
    }

    public function test_a_proof_asked_for_waits_only_its_time_and_only_on_a_live_session(): void
    {
        $signedIn = $this->callers->signedIn();
        $other = $this->callers->signedIn();
        $this->settings->set('freshProofRequestSeconds', 600);
        $proofs = $this->app->make(FreshProofs::class);
        $late = $this->ask($signedIn, 'registerClient', []);
        $ended = $this->ask($other, 'registerClient', []);
        $this->callOperation('DELETE', '/api/v1/people/'.$other['person']->public_id.'/signInSessions', headers: $other['headers'])->assertStatus(204);

        $this->travel(601)->seconds();

        $this->assertNull($proofs->awaiting((string) $late->json('id')));
        $this->assertNull($proofs->awaiting((string) $ended->json('id')));
    }

    public function test_a_personal_token_never_has_a_proof_whatever_its_session_holds(): void
    {
        $personal = $this->callers->withPersonalToken();
        $proof = new FreshProofRecord([
            'sign_in_session_id' => $personal['session']->id,
            'operation' => 'registerClient',
            'record_ids' => [],
            'return_address' => 'https://client.example.org/back',
            'state' => 'state-of-the-sample-client',
            'expires_at' => now()->addMinutes(10),
            'given_at' => now(),
            'given_with' => SignInFactor::Password,
        ]);
        DB::transaction(static fn (): bool => $proof->save());
        $verifier = $this->app->make(FreshProofVerifier::class);
        $caller = $this->callerOf($personal['headers']);

        $this->assertFalse($verifier->hasProof($caller, FreshProof::Each, 'registerClient', []));
        $this->assertFalse($verifier->hasProof($caller, FreshProof::Recent, 'registerClient', []));
    }

    /**
     * Ask for a proof through the operation.
     *
     * @param  array{client: Client, headers: array<string, string>}  $caller  The caller.
     * @param  string  $operationId  The operation.
     * @param  array<string, string>  $pathParameters  Its path parameters.
     * @param  ?string  $returnAddress  Where to come back; the client's own when null.
     * @return TestResponse<Response>
     */
    private function ask(array $caller, string $operationId, array $pathParameters, ?string $returnAddress = null): TestResponse
    {
        return $this->callOperation('POST', '/api/v1/freshProofRequests', [
            'operationId' => $operationId,
            'pathParameters' => (object) $pathParameters,
            'returnAddress' => $returnAddress ?? $caller['client']->redirect_uris[0],
            'state' => 'state-of-the-sample-client',
        ], $caller['headers']);
    }

    /**
     * Give a proof asked for, as the sign-in page would.
     *
     * @param  TestResponse<Response>  $asked  The answer that asked for it.
     */
    private function give(TestResponse $asked): void
    {
        $asked->assertStatus(201);
        $proofs = $this->app->make(FreshProofs::class);
        $proof = $proofs->awaiting((string) $asked->json('id'));
        $this->assertNotNull($proof);
        $proofs->give($proof, SignInFactor::Password);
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
