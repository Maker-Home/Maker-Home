<?php

declare(strict_types=1);

namespace Tests\Feature\People;

use App\Contracts\People\Suspensions;
use App\Contracts\SignIn\SignInSessions;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Enums\SignIn\SignInFactor;
use App\Enums\SignIn\SignInSessionEnd;
use App\Listeners\SignIn\EndSessionsOnSuspension;
use App\Models\People\Person;
use App\Models\People\Suspension;
use App\Models\SignIn\SignInSession;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Hooks\HookListeners;

/**
 * suspendPerson and reinstatePerson (docs/design.md MEM-10, SEC-21, API-15, API-18): a suspension takes
 * effect at once, with a reason, and through the hook it announces the sign-in part ends every sign-in
 * session of the person; reinstating lifts it, and standing follows the facts again. Both are a holder
 * of the permission's, with a reauthentication each time.
 */
final class SuspensionOperationsTest extends PeopleOperationsTestCase
{
    public function test_a_suspension_takes_effect_at_once_and_ends_the_person_s_sign_in_sessions_through_the_sign_in_part_s_hook(): void
    {
        $admin = $this->staff(Level::Manage, [Permission::MembersPersonSuspend, Permission::MembersPersonReinstate]);
        $person = $this->asSomeone(fn (): Person => $this->fixture->withSignIn());
        $session = $this->asSomeone(fn (): SignInSession => $this->app->make(SignInSessions::class)->start($person, SignInFactor::Password, 'Sample browser', '192.0.2.10'));

        $response = $this->callOperation('POST', '/api/v1/people/'.$person->public_id.'/suspend', ['reason' => 'Left the door propped open.'], $this->withTagOf('/api/v1/people/'.$person->public_id, $this->signedIn($admin)))->assertStatus(200);

        $response->assertJsonPath('suspended', true)->assertJsonPath('suspension.reason', 'Left the door propped open.')->assertJsonPath('suspension.suspendedBy', ['id' => $admin->public_id, 'name' => $admin->display_name])->assertJsonMissingPath('suspension.suspendedByPersonId');
        $this->assertTrue($this->app->make(Suspensions::class)->isSuspended($person));
        $hooks = $this->announced(HookName::MembershipSuspended);
        $this->assertSame($person->public_id, end($hooks)['personId'] ?? null);
        $this->assertContains(EndSessionsOnSuspension::class, $this->app->make(HookListeners::class)->of(HookName::MembershipSuspended));
        ['ids' => $ids, 'facts' => $facts] = HookAnnouncement::split((array) end($hooks));
        $this->asSomeone(function () use ($ids, $facts): void {
            $this->app->make(EndSessionsOnSuspension::class)->handle(new HookAnnouncement($this->ids->next(), HookName::MembershipSuspended, HookAnnouncement::VERSION, new \DateTimeImmutable, $ids, [], $facts, null, null, null));
        });
        $ended = $this->stored(SignInSession::class)->whereKey($session->id)->firstOrFail();
        $this->assertSame(SignInSessionEnd::Suspended, $ended->end_reason);
    }

    public function test_suspending_a_person_who_is_suspended_is_refused_and_keeps_the_first_reason(): void
    {
        $as = $this->signedIn($this->staff(Level::Manage, [Permission::MembersPersonSuspend, Permission::MembersPersonReinstate]));
        $person = $this->person();
        $path = '/api/v1/people/'.$person->public_id.'/suspension';
        $this->callOperation('PUT', $path, ['reason' => 'The first reason.'], $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(200);
        $this->hooks->announced = [];

        $this->callOperation('PUT', $path, ['reason' => 'A second reason.'], $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(409)->assertJsonPath('error.code', 'alreadySuspended');

        $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $as)->assertStatus(200)->assertJsonPath('suspension.reason', 'The first reason.');
        $this->assertSame([], $this->announced(HookName::MembershipSuspended));
    }

    public function test_reinstating_lifts_the_suspension_and_answers_the_person(): void
    {
        $admin = $this->staff(Level::Manage, [Permission::MembersPersonSuspend, Permission::MembersPersonReinstate]);
        $person = $this->asSomeone(fn (): Person => $this->fixture->suspended());
        $as = $this->signedIn($admin);

        $lifted = $this->callOperation('POST', '/api/v1/people/'.$person->public_id.'/reinstate', headers: $this->withTagOf('/api/v1/people/'.$person->public_id, $as))->assertStatus(200)->assertJsonPath('id', $person->public_id);
        $this->callOperation('POST', '/api/v1/people/'.$person->public_id.'/reinstate', headers: [...$as, 'If-Match' => (string) $lifted->json('etag')])->assertStatus(200);

        $this->assertFalse($this->app->make(Suspensions::class)->isSuspended($person));
        $this->assertSame($admin->id, $this->stored(Suspension::class)->where('person_id', $person->id)->value('lifted_by_person_id'));
        $this->callOperation('GET', '/api/v1/people/'.$person->public_id, headers: $as)->assertStatus(200)->assertJsonPath('suspended', false)->assertJsonPath('suspension', null);
    }

    public function test_suspending_needs_the_permission_a_reauthentication_and_a_reason_and_refuses_an_undeclared_field(): void
    {
        $person = $this->person();
        $path = '/api/v1/people/'.$person->public_id.'/suspension';
        $admin = $this->signedIn($this->staff(Level::Manage, [Permission::MembersPersonSuspend, Permission::MembersPersonReinstate]));

        $this->callOperation('PUT', $path, ['reason' => 'No.'], $this->withTagOf('/api/v1/people/'.$person->public_id, $this->signedIn($this->staff(Level::Manage))))->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        $this->callOperation('PUT', $path, [], $this->withTagOf('/api/v1/people/'.$person->public_id, $admin))->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['reason']]]);
        $this->callOperation('PUT', $path, ['reason' => 'No.', 'until' => 'later'], $this->withTagOf('/api/v1/people/'.$person->public_id, $admin))->assertStatus(400)->assertJsonStructure(['error' => ['fields' => ['until']]]);
        $this->reauthentications->given = false;
        $this->callOperation('PUT', $path, ['reason' => 'No.'], $this->withTagOf('/api/v1/people/'.$person->public_id, $admin))->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->callOperation('DELETE', $path, headers: $this->withTagOf('/api/v1/people/'.$person->public_id, $admin))->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');

        $this->assertFalse($this->app->make(Suspensions::class)->isSuspended($person));
    }

    public function test_a_member_answers_the_same_for_another_person_s_record_and_one_that_does_not_exist(): void
    {
        ['payer' => $payer, 'adult' => $adult] = $this->asSomeone(fn (): array => $this->fixture->household());
        $as = $this->signedIn($payer);

        foreach (['PUT' => ['reason' => 'No.'], 'DELETE' => null] as $method => $body) {
            $other = $this->callOperation($method, '/api/v1/people/'.$adult->public_id.'/suspension', $body, $as)->assertStatus(403);
            $missing = $this->callOperation($method, '/api/v1/people/'.$this->unknownId().'/suspension', $body, $as)->assertStatus(403);
            $this->assertSame($missing->json(), $other->json());
        }
        $this->assertFalse($this->app->make(Suspensions::class)->isSuspended($adult));
    }
}
