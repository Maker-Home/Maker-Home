<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendAuthenticators;

use App\Contracts\Permissions\SystemAdmins;
use App\Models\People\Person;
use App\Models\SecondFactor\Authenticator;
use App\Support\Refusal;
use App\Support\SecondFactor\FactorSetUp;
use App\Support\SecondFactor\PasskeyAddress;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Tests\Support\SecondFactor\SoftwareAuthenticator;

/**
 * readSecondFactors (docs/design.md SEC-2, SEC-21, R274): a person reads their own apps and passkeys by
 * id and name, each passkey with its address and whether it works at the frontend's, how many recovery
 * codes are left, and whether a set-up is due; nobody reads another's, and nothing secret is answered.
 */
final class ReadSecondFactorsTest extends FrontendAuthenticatorsTestCase
{
    public function test_a_person_reads_their_apps_and_passkeys_and_which_work_at_the_frontends_address(): void
    {
        $as = $this->signedIn();
        $person = $as['person'];
        $atServer = $this->registerPasskey($person, 'Laptop', null);
        $atFrontend = $this->registerPasskey($person, 'Key', $this->frontend->origin);
        $this->factors->useRecoveryCode($person, $atFrontend->recoveryCodes[0]);

        $read = $this->as('GET', $this->of($person, 'secondFactors'), $as);

        $read->assertStatus(200);
        $this->assertSame('no-store', $read->headers->get('Cache-Control'));
        $this->assertSame(array_map(static fn (Authenticator $app): string => $app->public_id, $this->factors->authenticatorsOf($person)), array_column((array) $read->json('authenticators'), 'id'));
        $this->assertSame([
            [$atServer->id->value, 'Laptop', rtrim((string) config('app.url'), '/'), false],
            [$atFrontend->id->value, 'Key', $this->frontend->origin, true],
        ], array_map(static fn (array $passkey): array => [$passkey['id'], $passkey['name'], $passkey['origin'], $passkey['worksHere']], (array) $read->json('passkeys')));
        $read->assertJsonPath('unusedRecoveryCodes', 9)->assertJsonPath('setUpDue', false);
        $this->assertStringNotContainsString($atFrontend->recoveryCodes[1], (string) $read->getContent());
    }

    public function test_each_app_answers_when_a_code_of_it_was_last_accepted_and_null_before(): void
    {
        $as = $this->signedIn(secondFactor: false);
        $person = $as['person'];
        $secret = $this->factors->newAuthenticator($person)->secret;
        $this->assertNotInstanceOf(Refusal::class, $this->factors->setUpAuthenticator($person, 'Phone', $secret, $this->codes->getCurrentOtp($secret)));

        $before = $this->as('GET', $this->of($person, 'secondFactors'), $as);
        $before->assertStatus(200)->assertJsonPath('authenticators.0.lastUsedAt', null);
        $this->assertArrayHasKey('lastUsedAt', (array) $before->json('authenticators.0'));
        $this->assertTrue($this->factors->codeMatches($person, $this->codes->oathTotp($secret, (int) $this->codes->getTimestamp() + 1)));
        $after = $this->as('GET', $this->of($person, 'secondFactors'), $as);

        $after->assertStatus(200);
        $this->assertSame('no-store', $after->headers->get('Cache-Control'));
        $this->assertSame(CarbonImmutable::now()->getTimestamp(), CarbonImmutable::parse((string) $after->json('authenticators.0.lastUsedAt'))->getTimestamp());
    }

    public function test_a_role_holder_with_no_second_factor_is_due_to_set_one_up(): void
    {
        $as = $this->signedIn(secondFactor: false);
        $member = $this->signedIn(secondFactor: false);
        $this->app->make(SystemAdmins::class)->make($as['person']);

        $this->as('GET', $this->of($as['person'], 'secondFactors'), $as)
            ->assertStatus(200)->assertJsonPath('authenticators', [])->assertJsonPath('passkeys', [])
            ->assertJsonPath('unusedRecoveryCodes', 0)->assertJsonPath('setUpDue', true);
        $this->as('GET', $this->of($member['person'], 'secondFactors'), $member)->assertStatus(200)->assertJsonPath('setUpDue', false);
    }

    public function test_another_persons_factors_are_refused_as_an_id_of_nobody_and_a_field_it_does_not_declare_is_refused(): void
    {
        $as = $this->signedIn();
        $theirs = $this->signedIn();

        $refused = $this->as('GET', $this->of($theirs['person'], 'secondFactors'), $as)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $nobody = $this->as('GET', '/people/'.$this->ids->next()->value.'/secondFactors', $as)->assertStatus(403);
        $this->assertSame($nobody->getContent(), $refused->getContent());
        $this->as('GET', $this->of($as['person'], 'secondFactors?type=authenticator'), $as)->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['type']]]);
    }

    public function test_it_needs_the_frontends_marked_key_and_a_browser_signed_in_to_the_tokens_session(): void
    {
        $as = $this->signedIn();
        $elsewhere = $this->signedIn($as['person']);

        $this->callOperation('GET', '/api/v1'.$this->of($as['person'], 'secondFactors'), headers: $as['token'])
            ->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->as('GET', $this->of($as['person'], 'secondFactors'), ['handle' => $elsewhere['handle'], 'token' => $as['token']])
            ->assertStatus(401)->assertJsonPath('error.code', 'signInNeeded');
    }

    /**
     * Register a passkey for the person through the second factor part, at the frontend's address or the
     * server's own.
     *
     * @param  Person  $person  The person.
     * @param  string  $name  What they call it.
     * @param  ?string  $origin  The frontend's address; null for the server's own.
     */
    private function registerPasskey(Person $person, string $name, ?string $origin): FactorSetUp
    {
        $request = Request::create('/');
        if ($origin !== null) {
            $request->attributes->set(PasskeyAddress::FIRST_PARTY_ORIGIN, $origin);
        }
        $this->app->instance('request', $request);
        $device = new SoftwareAuthenticator($origin ?? rtrim((string) config('app.url'), '/'));
        $begun = $this->factors->beginPasskey($person);
        $made = $this->factors->registerPasskey($person, $name, $begun->kept, $device->register($begun->forBrowser));
        $this->assertNotInstanceOf(Refusal::class, $made);

        return $made;
    }
}
