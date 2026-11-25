<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendAuthenticators;

use App\Models\SecondFactor\RecoveryCode;

/**
 * makeRecoveryCodes (docs/design.md SEC-2, SEC-59): a person with a second factor makes a new set of
 * recovery codes with a reauthentication, answered once, and the set they had stops working; a person with no
 * second factor is refused and nothing is made.
 */
final class MakeRecoveryCodesTest extends FrontendAuthenticatorsTestCase
{
    public function test_a_new_set_is_answered_once_and_the_old_set_stops_working(): void
    {
        $as = $this->signedIn();
        $person = $as['person'];
        $old = $this->factors->newRecoveryCodes($person);

        $made = $this->as('POST', $this->of($person, 'recoveryCodeSets'), $as);

        $made->assertStatus(201);
        $this->assertSame('no-store', $made->headers->get('Cache-Control'));
        $codes = (array) $made->json('codes');
        $this->assertCount(10, $codes);
        $this->assertSame(10, $this->factors->unusedRecoveryCodes($person));
        $this->assertFalse($this->factors->useRecoveryCode($person, $old[0]), 'The set the person had stops working.');
        $this->assertTrue($this->factors->useRecoveryCode($person, (string) $codes[0]));
        $this->assertNotSame($codes, (array) $this->as('POST', $this->of($person, 'recoveryCodeSets'), $as)->json('codes'), 'Each set is new.');
    }

    public function test_a_person_with_no_second_factor_is_refused_and_nothing_is_made(): void
    {
        $as = $this->signedIn(secondFactor: false);

        $this->as('POST', $this->of($as['person'], 'recoveryCodeSets'), $as)
            ->assertStatus(409)->assertJsonPath('error.code', 'noSecondFactor')->assertJsonPath('error.message', 'Recovery codes come with a second factor. Set one up first.');

        $this->assertSame(0, (new RecoveryCode)->newQuery()->where('person_id', $as['person']->id)->count());
    }

    public function test_another_persons_set_is_refused_a_body_is_refused_and_a_reauthentication_is_asked(): void
    {
        $as = $this->signedIn();
        $theirs = $this->signedIn();
        $their = $this->factors->newRecoveryCodes($theirs['person']);

        $this->as('POST', $this->of($theirs['person'], 'recoveryCodeSets'), $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->as('POST', $this->of($as['person'], 'recoveryCodeSets'), $as, ['count' => 5])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['count']]]);
        $this->reauthentications->given = false;
        $this->as('POST', $this->of($as['person'], 'recoveryCodeSets'), $as)->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');

        $this->assertTrue($this->factors->useRecoveryCode($theirs['person'], $their[0]), 'Their set still works.');
    }
}
