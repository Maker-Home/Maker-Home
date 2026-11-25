<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendAuthenticators;

use App\Enums\Catalogue\HookName;
use App\Models\SecondFactor\Authenticator;
use App\Models\SecondFactor\RecoveryCode;
use Illuminate\Support\Facades\DB;

/**
 * removeAuthenticator (docs/design.md SEC-2, SEC-59, NTF-9): a person removes one of their own apps with
 * a reauthentication; it is recorded and announced, and the last one takes the recovery codes with it. Another
 * person's app is not found under the caller's own path, and refused under theirs.
 */
final class RemoveAuthenticatorTest extends FrontendAuthenticatorsTestCase
{
    public function test_a_person_removes_their_last_app_and_its_recovery_codes_go_with_it(): void
    {
        $as = $this->signedIn();
        $person = $as['person'];
        $app = $this->factors->authenticatorsOf($person)[0];

        $removed = $this->as('DELETE', $this->of($person, 'authenticators/'.$app->public_id), $as);

        $removed->assertStatus(204)->assertContent('');
        $this->assertSame('no-store', $removed->headers->get('Cache-Control'));
        $this->assertSame([], $this->factors->authenticatorsOf($person));
        $this->assertSame(0, (new RecoveryCode)->newQuery()->where('person_id', $person->id)->count());
        $this->assertSame(1, DB::table('audit_entries')->where('record_public_id', $app->public_id)->where('action', 'deleted')->count());
        $this->assertSame([['personId' => $person->public_id, 'factor' => 'authenticatorCode']], $this->announced(HookName::SecondFactorRemoved));
        $this->as('DELETE', $this->of($person, 'authenticators/'.$app->public_id), $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
    }

    public function test_removing_one_of_two_keeps_the_other_and_the_codes(): void
    {
        $as = $this->signedIn();
        $person = $as['person'];
        $secret = $this->factors->newAuthenticator($person)->secret;
        $this->factors->setUpAuthenticator($person, 'Tablet', $secret, $this->codes->getCurrentOtp($secret));
        [$first, $second] = $this->factors->authenticatorsOf($person);

        $this->as('DELETE', $this->of($person, 'authenticators/'.$first->public_id), $as)->assertStatus(204);

        $this->assertSame([$second->public_id], array_map(static fn (Authenticator $app): string => $app->public_id, $this->factors->authenticatorsOf($person)));
        $this->assertSame(10, $this->factors->unusedRecoveryCodes($person));
    }

    public function test_another_persons_app_is_not_found_under_the_callers_path_and_refused_under_theirs_and_stays(): void
    {
        $as = $this->signedIn();
        $theirs = $this->signedIn();
        $their = $this->factors->authenticatorsOf($theirs['person'])[0];

        $this->as('DELETE', $this->of($as['person'], 'authenticators/'.$their->public_id), $as)->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->as('DELETE', $this->of($theirs['person'], 'authenticators/'.$their->public_id), $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->as('DELETE', $this->of($as['person'], 'authenticators/not-an-id'), $as)->assertStatus(404);

        $this->assertCount(1, $this->factors->authenticatorsOf($theirs['person']));
        $this->assertSame([], $this->announced(HookName::SecondFactorRemoved));
    }

    public function test_it_asks_a_reauthentication_each_time_and_refuses_a_body(): void
    {
        $as = $this->signedIn();
        $app = $this->factors->authenticatorsOf($as['person'])[0];

        $this->as('DELETE', $this->of($as['person'], 'authenticators/'.$app->public_id), $as, ['confirm' => true])
            ->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['confirm']]]);
        $this->reauthentications->given = false;
        $this->as('DELETE', $this->of($as['person'], 'authenticators/'.$app->public_id), $as)->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');

        $this->assertCount(1, $this->factors->authenticatorsOf($as['person']));
    }
}
