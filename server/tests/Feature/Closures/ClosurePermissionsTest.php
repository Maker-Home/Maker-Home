<?php

declare(strict_types=1);

namespace Tests\Feature\Closures;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\Permission;
use App\Models\Closures\Closure;
use App\Models\Events\Event;
use Carbon\CarbonImmutable;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * Who may declare a closure, lift one and read them (docs/design.md EVT-27, PRM-12, SEC-2): the critical
 * test set, since declaring cancels every class of a week and gives its money back. A role at the highest
 * level of events that may also post an announcement declares and lifts, with a fresh reauthentication and
 * not without one (the second permission is {@see ClosureAnnouncementsTest}'s); a role at the
 * view or the edit level reads them and declares nothing; a person with no role reads nothing; a personal
 * token is shut out; and a key may hold the reading and never the declaring.
 */
final class ClosurePermissionsTest extends ClosuresTestCase
{
    public function test_a_role_at_the_highest_level_of_events_declares_and_lifts_with_a_fresh_reauthentication(): void
    {
        $event = $this->aClass(3);
        [$admin, $as] = $this->signedIn([Permission::EventsClosureCreate, Permission::EventsClosureLift, Permission::MessagesBroadcastSend, Permission::MessagesAnnouncementCreate, Permission::MessagesAnnouncementDelete, Permission::MessagesAnnouncementEdit, Permission::MessagesBroadcastCancelSend]);
        $this->assertSame('manage', Permission::EventsClosureDeclare->level()?->value);

        $declared = $this->answered($this->declareClosure($this->closureBody([[$event, 'cancel']]), $as), 201, 'declaring')
            ->assertJsonPath('state', 'declared')->assertJsonPath('declaredBy.id', $admin->public_id)->assertJsonPath('reason', 'A storm is coming.');
        $this->assertStringContainsString('no-store', (string) $declared->headers->get('Cache-Control'));
        $this->assertNotNull($this->stored(Event::class)->whereKey($event->id)->sole()->canceled_at);
        $id = (string) $declared->json('id');

        $this->answered($this->lift($id, $as), 200, 'lifting')->assertJsonPath('state', 'lifted')->assertJsonPath('liftedBy.id', $admin->public_id);
        $this->assertSame($admin->id, $this->stored(Closure::class)->where('public_id', $id)->sole()->lifted_by_person_id);
    }

    public function test_without_a_fresh_reauthentication_nothing_is_declared_or_lifted(): void
    {
        $event = $this->aClass(3);
        $as = $this->boardAdmin();
        $id = (string) $this->declareClosure($this->closureBody(), $as)->assertStatus(201)->json('id');
        $before = $this->stored(Closure::class)->count();
        $this->reauthentications->given = false;

        $this->answered($this->declareClosure($this->closureBody([[$event, 'cancel']]), $as), 403, 'declaring')->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->answered($this->lift($id, $as), 403, 'lifting')->assertJsonPath('error.code', 'reauthenticationNeeded');

        $this->assertSame($before, $this->stored(Closure::class)->count());
        $this->assertNull($this->stored(Event::class)->whereKey($event->id)->sole()->canceled_at);
        $this->assertNull($this->stored(Closure::class)->where('public_id', $id)->sole()->lifted_at);
    }

    public function test_a_role_at_the_view_or_the_edit_level_reads_closures_and_declares_and_lifts_nothing(): void
    {
        $event = $this->aClass(3);
        $id = (string) $this->declareClosure($this->closureBody(), $this->boardAdmin())->assertStatus(201)->json('id');
        [, $viewer] = $this->signedIn([Permission::EventsClosureView]);
        [, $editor] = $this->signedIn([Permission::EventsEventSubmitAttendance, Permission::EventsEventAttendanceEdit, Permission::EventsEventCheckInDelete, Permission::EventsEventCheckInEdit]);
        $this->assertSame('edit', Permission::EventsAttendanceTake->level()?->value);

        foreach (['the view level' => $viewer, 'the edit level' => $editor] as $who => $as) {
            $this->answered($this->callOperation('GET', '/api/v1/closures/'.$id, headers: $as), 200, $who.' reading')->assertJsonPath('id', $id);
            $this->answered($this->callOperation('GET', '/api/v1/closures?limit=200', headers: $as), 200, $who.' listing');
            $this->answered($this->declareClosure($this->closureBody([[$event, 'cancel']]), $as), 403, $who.' declaring')->assertJsonPath('error.code', 'permissionMissing');
            $this->answered($this->lift($id, $as), 403, $who.' lifting')->assertJsonPath('error.code', 'permissionMissing');
        }
        $this->assertNull($this->stored(Event::class)->whereKey($event->id)->sole()->canceled_at);
        $this->assertNull($this->stored(Closure::class)->where('public_id', $id)->sole()->lifted_at);
    }

    public function test_a_person_with_no_role_reads_nothing_and_a_personal_token_is_shut_out(): void
    {
        $id = (string) $this->declareClosure($this->closureBody(), $this->boardAdmin())->assertStatus(201)->json('id');
        [, $plain] = $this->signedIn(person: $this->member(null));

        $this->answered($this->callOperation('GET', '/api/v1/closures', headers: $plain), 403, 'a member listing')->assertJsonPath('error.code', 'permissionMissing');
        $this->answered($this->callOperation('GET', '/api/v1/closures/'.$id, headers: $plain), 403, 'a member reading');
        $this->answered($this->declareClosure($this->closureBody(), $plain), 403, 'a member declaring');
    }

    public function test_a_key_reads_closures_and_never_declares_or_lifts_one(): void
    {
        $event = $this->aClass(3);
        $id = (string) $this->declareClosure($this->closureBody(), $this->boardAdmin())->assertStatus(201)->json('id');
        [, $admin] = $this->signedIn([Permission::SystemIntegrationKeyCreate, Permission::SystemIntegrationKeyDelete, Permission::SystemIntegrationKeyEdit, Permission::SystemIntegrationKeyReplace, Permission::EventsClosureCreate, Permission::EventsClosureLift, Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventMarkPosted, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit]);
        $made = $this->answered($this->makeKey($admin, [Permission::EventsClosureView, Permission::EventsEventCancel, Permission::EventsEventCreate, Permission::EventsEventEdit, Permission::EventsEventMarkPosted, Permission::EventsEventPublish, Permission::EventsEventRepeat, Permission::EventsEventAreaView, Permission::EventsEventChangeRequestListView, Permission::EventsEventPublisherEdit]), 201, 'a key given the reading');
        $key = ['MH-Integration-Key' => (string) $made->json('key')];

        $this->answered($this->callOperation('GET', '/api/v1/closures/'.$id, headers: $key), 200, 'a key reading')->assertJsonPath('id', $id);
        $this->answered($this->declareClosure($this->closureBody([[$event, 'cancel']]), $key), 403, 'a key declaring')->assertJsonPath('error.code', 'permissionMissing');
        $this->answered($this->lift($id, $key), 403, 'a key lifting')->assertJsonPath('error.code', 'permissionMissing');
        $this->assertNull($this->stored(Event::class)->whereKey($event->id)->sole()->canceled_at);
        $this->assertSame(0, $this->closureHooks(HookName::ClosureLifted, $id));
    }

    public function test_an_id_that_names_no_closure_is_not_found(): void
    {
        $as = $this->boardAdmin();

        $this->answered($this->callOperation('GET', '/api/v1/closures/'.$this->unknownId()->value, headers: $as), 404, 'reading')->assertJsonPath('error.code', 'notFound');
        $this->answered($this->lift($this->unknownId()->value, $as), 404, 'lifting')->assertJsonPath('error.code', 'notFound');
    }

    /**
     * Make an integration key holding some permissions.
     *
     * @param  array<string, string>  $admin  The headers of an admin who makes keys.
     * @param  list<Permission>  $permissions  What it holds.
     * @return TestResponse<Response>
     */
    private function makeKey(array $admin, array $permissions): TestResponse
    {
        return $this->callOperationFromRead('POST', '/api/v1/integrationKeys', [
            'name' => 'Key '.$this->unknownId()->value,
            'expiresAt' => CarbonImmutable::now()->addDays(30)->utc()->format('Y-m-d\TH:i:s\Z'),
            'permissions' => array_map(static fn (Permission $permission): string => $permission->value, $permissions),
        ], $admin);
    }
}
