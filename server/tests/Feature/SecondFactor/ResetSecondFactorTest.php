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
use App\Services\SecondFactor\ResetToSystemAdmins;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Notifications\NotificationCatalogue;
use App\Support\Notifications\NotificationTarget;
use App\Support\SecondFactor\FactorSetUp;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Tests\Support\SecondFactor\SoftwareAuthenticator;

/**
 * resetSecondFactor (docs/design.md SEC-61, SEC-21, SEC-59, NTF-9, AUD-3, D118): a system admin with a
 * fresh proof resets another person's lost second factor, and it takes effect at once: every factor and
 * recovery code goes, the person's browser sessions end, the change is recorded and announced, and the
 * notices go to the person on every channel and to every system admin. Nobody resets their own.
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
        $this->assertSame([], $this->checks->waysFor($person));
        $this->assertNowhere([$target['secret'], ...$target['recoveryCodes']], [(string) $response->getContent()]);
    }

    public function test_the_person_is_told_on_every_channel_and_every_system_admin_is_told(): void
    {
        $admin = $this->systemAdmin();
        $person = $this->withAuthenticator()['person'];
        $catalogue = $this->app->make(NotificationCatalogue::class);

        $toPerson = $catalogue->find('security.secondFactorReset');
        $toAdmins = $catalogue->find('security.secondFactorResetToAdmins');

        $this->assertNotNull($toPerson);
        $this->assertNotNull($toAdmins);
        $this->assertTrue($toPerson->everywhere);
        $this->assertFalse($toPerson->canBeTurnedOff);
        $this->assertFalse($toAdmins->canBeTurnedOff);
        $this->assertSame(HookName::SecondFactorReset, $toAdmins->hook);
        $split = HookAnnouncement::split(['personId' => $person->public_id]);
        $hook = new HookAnnouncement($this->ids->next(), HookName::SecondFactorReset, HookAnnouncement::VERSION, CarbonImmutable::now()->toDateTimeImmutable(), $split['ids'], [], $split['facts'], null, null, null);
        $told = array_map(static fn (NotificationTarget $target): ?string => $target->recipient->person?->public_id, $this->app->make(ResetToSystemAdmins::class)->targets($toAdmins, $hook));
        $this->assertContains($admin['person']->public_id, $told);
        $this->assertNotContains($person->public_id, $told);
    }

    public function test_nobody_resets_their_own_and_nothing_is_removed(): void
    {
        $admin = $this->systemAdmin();

        $response = $this->callOperation('POST', $this->path($admin['person']), headers: $admin['headers']);

        $response->assertStatus(422)->assertJsonPath('error.code', 'ownSecondFactor');
        $this->assertTrue($this->factors->isSetUp($admin['person']));
        $this->assertSame([], $this->announced(HookName::SecondFactorReset));
    }

    public function test_it_needs_the_permission_a_fresh_proof_and_no_input_and_an_unknown_person_is_not_found(): void
    {
        $admin = $this->systemAdmin();
        $member = $this->callers->signedIn();
        $person = $this->withAuthenticator()['person'];

        $this->callOperation('POST', $this->path($person), headers: $member['headers'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('POST', $this->path($person), ['now' => true], $admin['headers'])->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['now']]]);
        $this->callOperation('POST', '/api/v1/people/'.$this->ids->next()->value.'/secondFactorResets', headers: $admin['headers'])->assertStatus(404)->assertJsonPath('error.code', 'notFound');
        $this->callOperation('POST', $this->path($person))->assertStatus(401);
        $this->proofs->given = false;
        $this->callOperation('POST', $this->path($person), headers: $admin['headers'])->assertStatus(403)->assertJsonPath('error.code', 'freshProofNeeded');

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
        $this->app->make(SystemAdmins::class)->make($person);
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
        return '/api/v1/people/'.$person->public_id.'/secondFactorResets';
    }
}
