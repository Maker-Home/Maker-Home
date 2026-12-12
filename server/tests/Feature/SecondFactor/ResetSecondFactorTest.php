<?php

declare(strict_types=1);

namespace Tests\Feature\SecondFactor;

use App\Contracts\Permissions\SystemAdmins;
use App\Enums\Catalogue\HookName;
use App\Enums\SignIn\SignInSessionEnd;
use App\Models\People\Person;
use App\Models\SecondFactor\Authenticator;
use App\Models\SecondFactor\Passkey;
use App\Models\SecondFactor\RecoveryCode;
use App\Support\SecondFactor\FactorSetUp;
use Illuminate\Support\Facades\DB;
use Tests\Support\SecondFactor\SoftwareAuthenticator;

/**
 * resetSecondFactor (docs/design.md SEC-61, SEC-21, SEC-59, NTF-9, AUD-3, D118): a system admin with a
 * reauthentication resets another person's lost second factor, and it takes effect at once: every factor and
 * recovery code goes, the person's browser sessions end, and the change is recorded and announced
 * (the notices it makes are {@see ResetNoticesTest}'s). Nobody resets their own, and a person with no
 * second factor has nothing to reset.
 */
final class ResetSecondFactorTest extends SecondFactorTestCase
{
    public function test_a_reset_removes_every_factor_at_once_ends_the_sessions_and_announces(): void
    {
        $admin = $this->systemAdmin();
        $target = $this->withAuthenticator();
        $person = $target['person'];
        $device = new SoftwareAuthenticator(rtrim((string) config('app.url'), '/'));
        $registration = $this->factors->beginPasskey($person);
        $this->assertInstanceOf(FactorSetUp::class, $this->factors->registerPasskey($person, 'Key', $registration->kept, $device->register($registration->forBrowser)));
        $theirs = $this->callers->signedIn($person);
        $authenticatorId = $this->factors->authenticatorsOf($person)[0]->public_id;

        $response = $this->callOperation('POST', $this->path($person), headers: $admin['headers']);

        $response->assertStatus(204)->assertContent('');
        $this->assertSame('no-store', $response->headers->get('Cache-Control'), 'The answer is not to be stored.');
        $this->assertFalse($this->factors->isSetUp($person));
        $this->assertSame(0, (new Authenticator)->newQuery()->where('person_id', $person->id)->count());
        $this->assertSame(0, (new Passkey)->newQuery()->where('person_id', $person->id)->count());
        $this->assertSame(0, (new RecoveryCode)->newQuery()->where('person_id', $person->id)->count());
        $this->assertSame(SignInSessionEnd::SecondFactorReset, $this->stored($theirs['session'])->end_reason);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $theirs['headers'])->assertStatus(401);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $admin['headers'])->assertStatus(200);
        $this->assertSame([['personId' => $person->public_id]], $this->announced(HookName::SecondFactorReset));
        $this->assertSame(1, DB::table('audit_entries')->where('record_public_id', $authenticatorId)->where('action', 'deleted')->count());
        $this->assertSame([], $this->checks->listFactors($person));
        $this->assertNowhere([$target['secret'], ...$target['recoveryCodes']], [(string) $response->getContent()]);
    }

    public function test_nobody_resets_their_own_and_nothing_is_removed(): void
    {
        $admin = $this->systemAdmin();

        $response = $this->callOperation('POST', $this->path($admin['person']), headers: $admin['headers']);

        $response->assertStatus(422)->assertJsonPath('error.code', 'ownSecondFactor');
        $this->assertTrue($this->factors->isSetUp($admin['person']));
        $this->assertSame([], $this->announced(HookName::SecondFactorReset));
    }

    public function test_a_person_with_no_second_factor_is_refused_and_nothing_is_ended_or_announced(): void
    {
        $admin = $this->systemAdmin();
        $person = $this->people->withSignIn();
        $theirs = $this->callers->signedIn($person, secondFactor: false);

        $response = $this->callOperation('POST', $this->path($person), headers: $admin['headers']);

        $response->assertStatus(409)->assertJsonPath('error.code', 'noSecondFactor');
        $this->assertNull($this->stored($theirs['session'])->ended_at);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: $theirs['headers'])->assertStatus(200);
        $this->assertSame([], $this->announced(HookName::SecondFactorReset));
    }

    public function test_it_needs_the_permission_a_reauthentication_and_no_input_and_an_unknown_person_is_not_found(): void
    {
        $admin = $this->systemAdmin();
        $member = $this->callers->signedIn();
        $person = $this->withAuthenticator()['person'];

        $this->callOperation('POST', $this->path($person), headers: $member['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('POST', $this->path($person), ['now' => true], $admin['headers'])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['now']]]);
        $this->callOperation('POST', '/api/v1/people/'.$this->ids->next()->value.'/secondFactors/reset', headers: $admin['headers'])->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('POST', $this->path($person))->assertStatus(401);
        $this->reauthentications->given = false;
        $this->callOperation('POST', $this->path($person), headers: $admin['headers'])->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');

        $this->assertTrue($this->factors->isSetUp($person));
        $this->assertSame([], $this->announced(HookName::SecondFactorReset));
    }

    public function test_a_system_admin_with_no_factor_proven_is_told_a_second_factor_is_needed(): void
    {
        $admin = $this->systemAdmin(secondFactor: false);
        $person = $this->withAuthenticator()['person'];

        $this->callOperation('POST', $this->path($person), headers: $admin['headers'])->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded');

        $this->assertTrue($this->factors->isSetUp($person));
    }

    /**
     * A system admin, made through the permissions part's own service, signed in with a token.
     *
     * @param  bool  $secondFactor  Whether a second factor is proven in the session.
     * @return array{person: Person, headers: array<string, string>}
     */
    private function systemAdmin(bool $secondFactor = true): array
    {
        $person = $this->withAuthenticator()['person'];
        $this->app->make(SystemAdmins::class)->grant($person);
        $signedIn = $this->callers->signedIn($person, secondFactor: $secondFactor);

        return ['person' => $person, 'headers' => $signedIn['headers']];
    }

    /**
     * The operation's path for a person.
     *
     * @param  Person  $person  The person whose factor is reset.
     */
    private function path(Person $person): string
    {
        return '/api/v1/people/'.$person->public_id.'/secondFactors/reset';
    }
}
