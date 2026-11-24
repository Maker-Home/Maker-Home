<?php

declare(strict_types=1);

namespace Tests\Feature\SignIn;

use App\Contracts\PermissionAnswer;
use App\Contracts\SignIn\Reauthentications;
use App\Enums\Catalogue\Reauthentication;
use App\Enums\SignIn\SignInFactor;
use App\Models\SignIn\Reauthentication as ReauthenticationRecord;
use App\Models\SignIn\SignInSession;
use Illuminate\Support\Facades\DB;
use Tests\Support\Api\EveryRecordPermissionAnswer;
use Tests\Support\Api\RunAgainOperations;
use Tests\Support\Audit\AuditedThing;
use Tests\Support\Audit\AuditTestTables;
use Tests\Support\Audit\Things;

/**
 * A reauthentication given for one call of an operation that asks each time is claimed by the try that commits
 * (docs/design.md SEC-59, API-28): a write the database stopped is run again whole, and its second try claims
 * the reauthentication again, so a later call holding it is refused.
 */
final class ReauthenticationRunAgainTest extends SignInTestCase
{
    public function test_a_try_run_again_claims_the_reauthentication_again_and_a_later_call_holding_it_is_refused(): void
    {
        AuditTestTables::ensure();
        $script = RunAgainOperations::register($this->app, Reauthentication::Each);
        $this->app->instance(PermissionAnswer::class, new EveryRecordPermissionAnswer(true));
        $thing = DB::transaction(static fn (): AuditedThing => Things::create(['name' => 'thing-'.bin2hex(random_bytes(4))]));
        $thingId = (string) $thing->getAttribute('public_id');
        $signedIn = $this->callers->signedIn();
        $asked = $this->callOperation('POST', '/api/v1/tokens/current/requestReauthentication', [
            'operationId' => 'renameThing',
            'pathParameters' => (object) ['thingId' => $thingId],
            'returnAddress' => $signedIn['client']->redirect_uris[0],
            'state' => 'state-of-the-sample-client',
        ], $signedIn['headers'])->assertStatus(201);
        $reauthentication = (new ReauthenticationRecord)->newQuery()->where('public_id', $asked->json('id'))->firstOrFail();
        $session = (new SignInSession)->newQuery()->whereKey($reauthentication->sign_in_session_id)->firstOrFail();
        $this->assertInstanceOf(ReauthenticationRecord::class, $this->app->make(Reauthentications::class)->give($reauthentication, $session, SignInFactor::AuthenticatorCode));
        $script->failures = [1 => '40P01'];

        $this->callOperation('POST', RunAgainOperations::PATH.$thingId, ['name' => 'renamed-once'], [...$signedIn['headers'], 'Idempotency-Key' => 'run-again-'.bin2hex(random_bytes(6))])
            ->assertStatus(200);

        $this->assertSame(2, $script->runs);
        $this->assertSame(1, DB::table('reauthentication_uses')->where('reauthentication_id', $reauthentication->id)->count(), 'The second try claimed it.');
        $this->callOperation('POST', RunAgainOperations::PATH.$thingId, ['name' => 'renamed-twice'], [...$signedIn['headers'], 'Idempotency-Key' => 'run-again-'.bin2hex(random_bytes(6))])
            ->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->assertSame(2, $script->runs);
    }
}
